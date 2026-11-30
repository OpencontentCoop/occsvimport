<?php
/**
 * POST validation_id: accoda l'import controllato. Il browser non può cambiare cosa viene importato:
 * si rilegge tutto dal server (D11) e si riverificano utente, scadenza, hash e permessi (D5).
 */
SafeImportHttp::requireMethod('POST');
$startedAt = microtime(true);
$http = eZHTTPTool::instance();
$id = (string)$http->postVariable('ValidationID', '');
if (!ImportGuard::isValidValidationId($id)) {
    SafeImportHttp::fail('validation_not_found', [], 404);
}

$record = SafeImportStore::loadRecord($id);
$csv = $record ? SafeImportStore::loadCsv($id) : null;
if (!$record || $csv === null) {
    SafeImportHttp::fail('validation_not_found', [], 404);
}
// un id di un altro utente è "non trovato", non "vietato"
if ((int)$record['user_id'] !== (int)eZUser::currentUserID()) {
    SafeImportHttp::fail('validation_not_found', [], 404);
}
$conflict = ImportGuard::confirmedConflict($record);
if ($conflict !== null) {
    SafeImportHttp::fail($conflict['code'], $conflict['params'], 409);
}

$access = SafeImportAccess::authorize((int)$record['node_id'], (string)$record['class']);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
SafeImportStore::purgeExpired($access['config']);
$check = ImportGuard::checkValidation($record, eZUser::currentUserID(), hash('sha256', $csv), time(), (int)$access['config']['RetentionMinutes']);
if (!$check['ok']) {
    SafeImportLog::event('confirm_rejected', ['code' => $check['code'], 'validation' => substr($id, 0, 8)]);
    SafeImportHttp::fail($check['code'], [], $check['code'] === 'validation_not_found' ? 404 : 410);
}

$queued = SafeImportQueue::enqueue($record, eZUser::currentUserID(), $access['config']);
if (!$queued['ok']) {
    SafeImportLog::event('confirm_rejected', ['code' => $queued['code'], 'validation' => substr($id, 0, 8)]);
    SafeImportHttp::fail($queued['code'], $queued['params'], 409);
}
$started = SafeImportQueue::launch();

$importId = (int)$queued['item']->attribute('id');
SafeImportLog::event('confirm', ['import' => $importId, 'validation' => substr($id, 0, 8), 'node' => (int)$record['node_id'], 'class' => $record['class'], 'new' => (int)$record['new'], 'started' => $started ? 1 : 0, 'ms' => (int)round((microtime(true) - $startedAt) * 1000)]);
SafeImportHttp::json(['ok' => true, 'import_id' => $importId, 'code' => 'IMP-' . $importId, 'started' => $started]);
