<?php
/**
 * GET NodeID: i tipi di contenuto che l'utente può caricare in blocco in questa pagina
 * (classe abilitata, importabile, permesso di creazione), con le colonne che hanno un elenco di valori.
 * Alimenta la voce "Altro" della toolbar: nessun errore se non c'è nulla, solo elenco vuoto.
 */
SafeImportHttp::requireMethod('GET');
$nodeId = SafeImportHttp::nodeId(eZHTTPTool::instance()->getVariable('NodeID', 0));
$config = SafeImportConfig::fromIni();
$classes = [];
foreach ($config['EnabledClasses'] as $identifier) {
    $access = SafeImportAccess::authorize($nodeId, $identifier, false);
    if (!$access['ok']) {
        continue;
    }
    // un elenco per ogni insieme di valori ammessi: campi diversi che puntano agli stessi contenuti
    // (es. sei campi "documenti correlati") hanno lo stesso elenco e si mostrano una volta sola
    $groups = [];
    foreach ($access['descriptors'] as $d) {
        if (!ClassImportability::isImportable($d) || !in_array($d['type'], ['ezselection', 'eztags', 'ezobjectrelation', 'ezobjectrelationlist'], true)) {
            continue;
        }
        if ($d['type'] === 'eztags') {
            $signature = 'tag:' . (int)$d['rootTagId'] . ':' . (int)!empty($d['hideRoot']);
        } elseif ($d['type'] === 'ezselection') {
            $signature = 'sel:' . md5(json_encode($d['options']));
        } else {
            $constraints = (array)$d['classConstraints'];
            sort($constraints);
            $signature = 'rel:' . implode(',', $constraints);
        }
        $groups[$signature][] = ['identifier' => $d['identifier'], 'name' => $d['name'] !== '' ? $d['name'] : $d['identifier']];
    }
    $columns = [];
    $names = [];
    foreach ($groups as $members) {
        $names[CsvValueNormalizer::compareKey($members[0]['name'])] = isset($names[CsvValueNormalizer::compareKey($members[0]['name'])]) ? $names[CsvValueNormalizer::compareKey($members[0]['name'])] + 1 : 1;
    }
    foreach ($groups as $members) {
        $first = $members[0];
        $label = $names[CsvValueNormalizer::compareKey($first['name'])] > 1 ? $first['name'] . ' [' . $first['identifier'] . ']' : $first['name'];
        if (count($members) > 1) {
            // più campi, stesso elenco: una voce sola, con i nomi dei campi a cui vale
            $label = count($members) === 2
                ? $members[0]['name'] . ', ' . $members[1]['name']
                : $first['name'] . ' e altri ' . (count($members) - 1) . ' campi con lo stesso elenco';
        }
        $columns[] = ['identifier' => $first['identifier'], 'name' => $first['name'], 'label' => $label, 'fields' => count($members)];
    }
    $classes[] = [
        'identifier' => $identifier,
        'name' => (string)$access['class']->attribute('name'),
        'value_columns' => $columns,
        'max_rows' => (int)$config['MaxRows'],
        'max_mb' => (int)max(1, floor($config['MaxFileSizeBytes'] / 1048576)),
        // modello alternativo al CSV scaricabile (TemplateUrl[<classe>], solo https): assente se non configurato
        'template_url' => SafeImportConfig::templateUrl($config, $identifier),
    ];
}
SafeImportHttp::json(['ok' => true, 'classes' => $classes]);
