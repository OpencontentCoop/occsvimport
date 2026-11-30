<?php
/**
 * POST: controlla il file (CSV o link a Google Fogli) senza scrivere nulla.
 * Risponde sempre JSON. Vedi SafeImportPipeline.
 */
SafeImportHttp::requireMethod('POST');
$startedAt = microtime(true);
$source = 'csv';
// PHP rifiuta un upload oltre i suoi limiti prima del nostro codice: si riconosce qui, con il messaggio giusto
// (limite effettivo = il più basso tra la nostra configurazione e upload_max_filesize / post_max_size)
$upload = ImportGuard::checkUpload(
    isset($_FILES['ImportFile']) ? $_FILES['ImportFile'] : null,
    isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0,
    !empty($_POST) || !empty($_FILES)
);
if (!$upload['ok']) {
    $limit = ImportGuard::effectiveMax((int)SafeImportConfig::fromIni()['MaxFileSizeBytes'], ImportGuard::iniBytes(ini_get('upload_max_filesize')), ImportGuard::iniBytes(ini_get('post_max_size')));
    SafeImportLog::event('validate_rejected', ['code' => $upload['code'], 'limit_bytes' => $limit]);
    SafeImportHttp::fail($upload['code'], ['massimo' => max(1, (int)floor($limit / 1048576))]);
}
$http = eZHTTPTool::instance();
$nodeId = SafeImportHttp::nodeId($http->postVariable('NodeID', 0));
$classIdentifier = (string)$http->postVariable('ClassIdentifier', '');

$access = SafeImportAccess::authorize($nodeId, $classIdentifier);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
$config = $access['config'];
// un annullamento grande è ancora in corso su questa pagina e classe: il confronto con l'esistente non sarebbe affidabile
$undoing = SafeImportQueue::undoInProgress($nodeId, $classIdentifier, $config);
if ($undoing !== null) {
    SafeImportLog::event('validate_rejected', ['code' => 'undo_running', 'node' => $nodeId, 'class' => $classIdentifier, 'import' => $undoing]);
    SafeImportHttp::fail('undo_running', ['codice' => $undoing], 409);
}
SafeImportStore::purgeExpired($config);
SafeImportStore::trimUser((int)eZUser::currentUserID(), (int)$config['MaxPendingValidations']);
$max = (int)$config['MaxFileSizeBytes'];

// --- sorgente: tutte producono soltanto i byte del CSV
$bytes = null;
$sheetUrl = trim((string)$http->postVariable('GoogleSheetUrl', ''));
if (eZHTTPFile::canFetch('ImportFile')) {
    $file = eZHTTPFile::fetch('ImportFile');
    $path = $file->attribute('filename');
    $extension = strtolower(pathinfo((string)$file->attribute('original_filename'), PATHINFO_EXTENSION));
    $raw = (string)file_get_contents($path, false, null, 0, $max + 1);
    // solo CSV: un altro formato (xlsx, zip, anche se rinominato .csv) riceve un messaggio chiaro
    if ($extension === 'csv' && SafeImportSource::looksLikeHtml($raw)) {
        SafeImportLog::event('validate_rejected', ['code' => 'file_is_html', 'node' => $nodeId, 'class' => $classIdentifier, 'bytes' => strlen($raw)]);
        SafeImportHttp::json(['ok' => true, 'valid' => false, 'fatal' => ['code' => 'file_is_html', 'message' => CsvImportMessages::text('file_is_html')]]);
    }
    if ($extension !== 'csv' || SafeImportSource::looksLikeZip($raw)) {
        SafeImportLog::event('validate_rejected', ['code' => 'file_not_csv', 'node' => $nodeId, 'class' => $classIdentifier, 'bytes' => strlen($raw)]);
        SafeImportHttp::json(['ok' => true, 'valid' => false, 'fatal' => ['code' => 'file_not_csv', 'message' => CsvImportMessages::text('file_not_csv')]]);
    }
    if (strlen($raw) > $max) {
        SafeImportLog::event('validate_rejected', ['code' => 'file_too_big', 'node' => $nodeId, 'class' => $classIdentifier, 'bytes' => strlen($raw)]);
        SafeImportHttp::fail('file_too_big', ['massimo' => (int)floor($max / 1048576)]);
    }
    $bytes = $raw;
} elseif ($sheetUrl !== '') {
    $source = 'sheet';
    $parsed = SafeImportSource::parseSheetUrl($sheetUrl);
    if (!$parsed['ok']) {
        SafeImportHttp::json(['ok' => true, 'valid' => false, 'fatal' => ['code' => $parsed['code'], 'message' => CsvImportMessages::text($parsed['code'])]]);
    }
    $sheet = SafeImportSource::fetchSheet($parsed['exportUrl'], $max);
    if (!$sheet['ok']) {
        SafeImportLog::event('validate_rejected', ['code' => $sheet['code'], 'node' => $nodeId, 'class' => $classIdentifier, 'source' => 'sheet']);
        SafeImportHttp::json(['ok' => true, 'valid' => false, 'fatal' => ['code' => $sheet['code'], 'message' => CsvImportMessages::text($sheet['code'], $sheet['params'])]]);
    }
    $bytes = SafeImportSource::commaToSemicolon($sheet['bytes']); // Google esporta con la virgola
} else {
    SafeImportHttp::fail('source_missing');
}

// --- controllo
$existing = EzImportClass::existingChildrenForKeys($nodeId, $classIdentifier, $access['descriptors'], $access['keyColumns']);
$res = SafeImportPipeline::run($bytes, $access['descriptors'], $access['keyColumns'], new EzReferenceResolver(), $existing, $config, EzImportClass::lastPreload());
$report = $res['report'];
$counts = $res['counts'];
$valid = !$res['fatal'] && !$report->hasErrors();
SafeImportLog::event('validate', [
    'node' => $nodeId,
    'class' => $classIdentifier,
    'source' => $source,
    'bytes' => strlen($bytes),
    'rows' => (int)$counts['rows'],
    'new' => (int)$counts['new'],
    'identical' => (int)$counts['identical'],
    'error_rows' => (int)$counts['errors'],
    'warnings' => (int)$counts['warnings'],
    'valid' => $valid ? 1 : 0,
    'fatal' => $res['fatal'] ? $res['fatal']['code'] : null,
    'ms' => (int)round((microtime(true) - $startedAt) * 1000),
    'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
]);

$id = ImportGuard::newValidationId();
$record = [
    'id' => $id,
    'user_id' => (int)eZUser::currentUserID(),
    'node_id' => $nodeId,
    'class' => $classIdentifier,
    'hash' => hash('sha256', $res['text']),
    'created' => time(),
    'errors' => $valid ? 0 : max(1, (int)$counts['errors'] + ($res['fatal'] ? 1 : 0)),
    'new' => (int)$counts['new'],
    'identical' => (int)$counts['identical'],
];
$validationId = null;
$annotated = false;
if ($valid && $counts['new'] > 0) {
    SafeImportStore::saveRecord($id, $record);
    SafeImportStore::saveCsv($id, $res['text']);
    $validationId = $id;
} elseif (!$res['fatal'] && $report->hasErrors() && !empty($res['originalRows'])) {
    // il CSV originale non si conserva: resta solo il file con l'esito, fino alla scadenza
    SafeImportStore::saveRecord($id, $record);
    SafeImportStore::saveAnnotated($id, $report->toAnnotatedCsv($res['headers'], $res['originalRows']));
    $validationId = $id;
    $annotated = true;
}

$errors = [];
$warnings = [];
foreach ($report->rows() as $entry) {
    $line = ['row' => $entry['row'], 'column' => $entry['column'], 'code' => $entry['code'], 'message' => $entry['message']];
    if ($entry['level'] === 'error') {
        $errors[] = $line;
    } else {
        $warnings[] = $line;
    }
}

SafeImportHttp::json([
    'ok' => true,
    'valid' => $valid,
    'nothing_to_do' => $valid && $counts['new'] === 0,
    'validation_id' => $valid ? ($counts['new'] > 0 ? $validationId : null) : null,
    'error_report_id' => $annotated ? $validationId : null,
    'counts' => $counts,
    'fatal' => $res['fatal'] ? ['code' => $res['fatal']['code'], 'message' => CsvImportMessages::text($res['fatal']['code'], $res['fatal']['params'])] : null,
    'errors' => array_slice($errors, 0, 200),
    'errors_total' => count($errors),
    'warnings' => CsvImportReport::limitWarnings($warnings, 20),
    'preview' => $res['preview'],
]);
