<?php
/**
 * GET NodeID, ClassIdentifier, Column: elenco dei valori ammessi di una colonna (CSV).
 */
SafeImportHttp::requireMethod('GET');
$http = eZHTTPTool::instance();
$classIdentifier = (string)$http->getVariable('ClassIdentifier', '');
$access = SafeImportAccess::authorize(SafeImportHttp::nodeId($http->getVariable('NodeID', 0)), $classIdentifier);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
$column = (string)$http->getVariable('Column', '');
$found = null;
// prima l'identificatore (unico), poi il nome (può essere doppio: vale il primo)
foreach ($access['descriptors'] as $d) {
    if (ClassImportability::isImportable($d) && $d['identifier'] === $column) {
        $found = $d;
        break;
    }
}
if (!$found) {
    $wanted = CsvFileReader::normalizeHeader($column);
    foreach ($access['descriptors'] as $d) {
        if (ClassImportability::isImportable($d) && (CsvFileReader::normalizeHeader($d['identifier']) === $wanted || CsvFileReader::normalizeHeader($d['name']) === $wanted)) {
            $found = $d;
            break;
        }
    }
}
$rows = null;
if ($found && $found['type'] === 'ezselection') {
    $rows = array_map(function ($name) {
        return [$name];
    }, array_column($found['options'], 'name'));
    $header = [$found['name']];
} elseif ($found && $found['type'] === 'eztags') {
    $rows = array_map(function ($path) {
        return [$path];
    }, (new EzReferenceResolver())->tagEntries($found['rootTagId'], $found['hideRoot']));
    $header = [$found['name'] . ' (se un nome compare più volte, scrivi il percorso: Padre/Figlio)'];
    if (empty($rows)) {
        $rows = [[CsvImportMessages::text('values_empty')]];
    }
} elseif ($found && in_array($found['type'], ['ezobjectrelation', 'ezobjectrelationlist'], true)) {
    $entries = (new EzReferenceResolver())->entries($found['classConstraints'], 5000);
    // il codice serve solo a distinguere contenuti con lo stesso nome: la colonna c'è solo se ce ne sono,
    // e solo su quelle righe (altrimenti sembra un campo da compilare)
    $count = [];
    foreach ($entries as $e) {
        $key = CsvValueNormalizer::compareKey($e['name']);
        $count[$key] = isset($count[$key]) ? $count[$key] + 1 : 1;
    }
    $hasDuplicates = count(array_filter($count, function ($n) {
        return $n > 1;
    })) > 0;
    $rows = [];
    foreach ($entries as $e) {
        $duplicate = $count[CsvValueNormalizer::compareKey($e['name'])] > 1;
        $rows[] = $hasDuplicates ? [$e['name'], $duplicate ? $e['code'] : ''] : [$e['name']];
    }
    $header = $hasDuplicates ? [$found['name'], 'Codice (solo per i nomi doppi: scrivilo al posto del nome)'] : [$found['name']];
    if (empty($rows)) {
        $rows = [[CsvImportMessages::text('values_empty')]];
    }
}
if ($rows === null) {
    SafeImportHttp::fail('column_unknown_values', ['colonna' => (string)$http->getVariable('Column', '')], 404);
}
$h = fopen('php://temp', 'r+');
fputcsv($h, $header, ';', '"', '');
foreach ($rows as $row) {
    fputcsv($h, array_map(['CsvImportReport', 'neutralize'], $row), ';', '"', '');
}
rewind($h);
SafeImportHttp::csv($classIdentifier . '-valori.csv', "\xEF\xBB\xBF" . stream_get_contents($h));
