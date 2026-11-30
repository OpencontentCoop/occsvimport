<?php
/**
 * GET NodeID, ClassIdentifier: modello CSV con le intestazioni giuste e una riga di esempio.
 */
SafeImportHttp::requireMethod('GET');
$http = eZHTTPTool::instance();
$classIdentifier = (string)$http->getVariable('ClassIdentifier', '');
$access = SafeImportAccess::authorize(SafeImportHttp::nodeId($http->getVariable('NodeID', 0)), $classIdentifier);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}

$header = [];
$example = [];
$labels = CsvRowValidator::headerLabels($access['descriptors']);
foreach ($access['descriptors'] as $d) {
    if (!ClassImportability::isImportable($d)) {
        continue;
    }
    $header[] = $labels[$d['identifier']];
    switch ($d['type']) {
        case 'ezinteger':
            $example[] = '1';
            break;
        case 'ezboolean':
            $example[] = 'sì';
            break;
        case 'ezfloat':
            $example[] = '12,5';
            break;
        case 'ezdate':
            $example[] = '31/12/2025';
            break;
        case 'ezurl':
            $example[] = 'https://www.example.org';
            break;
        case 'ezselection':
            $example[] = !empty($d['options']) ? $d['options'][0]['name'] : '';
            break;
        case 'ezobjectrelation':
        case 'ezobjectrelationlist':
            $example[] = 'Nome del contenuto';
            break;
        case 'eztags':
            $example[] = 'Nome della voce';
            break;
        case 'ezxmltext':
            $example[] = 'Testo semplice oppure HTML';
            break;
        default:
            $example[] = 'Testo';
    }
}
$h = fopen('php://temp', 'r+');
fputcsv($h, $header, ';', '"', '');
fputcsv($h, $example, ';', '"', '');
rewind($h);
SafeImportHttp::csv($classIdentifier . '-modello.csv', "\xEF\xBB\xBF" . stream_get_contents($h));
