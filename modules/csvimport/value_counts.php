<?php
/**
 * GET NodeID, ClassIdentifier: quanti valori ammessi ha ogni colonna con un elenco (selezioni e collegamenti).
 * Si chiama solo all'apertura del modale (non a ogni pagina): serve a nascondere i link degli elenchi vuoti.
 */
SafeImportHttp::requireMethod('GET');
$http = eZHTTPTool::instance();
$access = SafeImportAccess::authorize(SafeImportHttp::nodeId($http->getVariable('NodeID', 0)), (string)$http->getVariable('ClassIdentifier', ''), false);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
$resolver = new EzReferenceResolver();
$counts = [];
foreach ($access['descriptors'] as $d) {
    if (!ClassImportability::isImportable($d)) {
        continue;
    }
    if ($d['type'] === 'ezselection') {
        $counts[$d['identifier']] = count($d['options']);
    } elseif ($d['type'] === 'eztags') {
        $counts[$d['identifier']] = count($resolver->tagEntries($d['rootTagId'], $d['hideRoot']));
    } elseif (in_array($d['type'], ['ezobjectrelation', 'ezobjectrelationlist'], true)) {
        // serve solo a sapere se l'elenco è vuoto: 1 = c'è almeno un valore (nessun conteggio completo)
        $counts[$d['identifier']] = $resolver->hasEntries($d['classConstraints']) ? 1 : 0;
    }
}
SafeImportHttp::json(['ok' => true, 'counts' => $counts]);
