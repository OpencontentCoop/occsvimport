<?php
/**
 * GET NodeID, ClassIdentifier: gli import della pagina con l'esito da mostrare.
 */
SafeImportHttp::requireMethod('GET');
$http = eZHTTPTool::instance();
$nodeId = SafeImportHttp::nodeId($http->getVariable('NodeID', 0));
$classIdentifier = (string)$http->getVariable('ClassIdentifier', '');
$access = SafeImportAccess::authorize($nodeId, $classIdentifier);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}

$items = [];
foreach (SafeImportQueue::itemsFor($nodeId, $classIdentifier, $access['config'], 10) as $entry) {
    $item = $entry['item'];
    $state = $entry['state'];
    $items[] = [
        'import_id' => (int)$item->attribute('id'),
        'code' => 'IMP-' . $item->attribute('id'),
        'requested_time' => date('d/m/Y H:i', (int)$item->attribute('requested_time')),
        'state' => $state['state'],
        'message' => $state['message'],
        'delayed' => $state['delayed'],
        'created' => $state['created'],
        'undo_available' => $state['undo_available'] && (int)$item->attribute('user_id') === (int)eZUser::currentUserID(),
        'undo_expired' => $state['undo_expired'],
        'undo_progress' => isset($state['undo_progress']) ? $state['undo_progress'] : null,
        'own' => (int)$item->attribute('user_id') === (int)eZUser::currentUserID(),
    ];
}
// "Sposta nel cestino" solo per l'ULTIMO import in assoluto della pagina. Se è già annullato (o non annullabile),
// non compare su nessun altro: altrimenti, annullando l'ultimo, il pulsante passerebbe a quello precedente
// e sembrerebbe non essere mai sparito. Annullare un import vecchio con altri sopra è il modo di fare confusione.
foreach ($items as $k => $i) {
    if ($k > 0) {
        $items[$k]['undo_available'] = false;
    }
}
$active = false;
foreach ($items as $i) {
    if (in_array($i['state'], ['queued', 'running'], true)) {
        $active = true;
    }
}
SafeImportHttp::json(['ok' => true, 'items' => $items, 'active' => $active]);
