<?php
/**
 * GET ValidationID: il file con la colonna "Esito" riga per riga (solo per chi ha caricato).
 */
SafeImportHttp::requireMethod('GET');
$id = (string)eZHTTPTool::instance()->getVariable('ValidationID', '');
if (!ImportGuard::isValidValidationId($id)) {
    SafeImportHttp::fail('validation_not_found', [], 404);
}
$record = SafeImportStore::loadRecord($id);
$annotated = $record ? SafeImportStore::loadAnnotated($id) : null;
if (!$record || $annotated === null || (int)$record['user_id'] !== (int)eZUser::currentUserID()) {
    SafeImportHttp::fail('validation_not_found', [], 404);
}
$access = SafeImportAccess::authorize((int)$record['node_id'], (string)$record['class']);
if (!$access['ok']) {
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
SafeImportHttp::csv($record['class'] . '-esito.csv', $annotated);
