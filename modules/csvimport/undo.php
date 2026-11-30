<?php
/**
 * POST ImportID: sposta nel cestino i contenuti creati da un import (D9), A LOTTI.
 *
 * Una richiesta web ha un tempo massimo (30-60 s) e ogni contenuto costa circa 0,14 s: un import grande non
 * si annulla in una richiesta sola. Ogni chiamata toglie al massimo UndoBatchSize contenuti (e si ferma comunque
 * dopo UndoBatchSeconds), salva dove è arrivata e risponde con l'avanzamento; il browser richiama finché `done`.
 * Se si interrompe (chiusura del modale, rete) l'annullamento si riprende da dove era: lo stato sta nel risultato.
 *
 * Sicurezza: solo chi ha caricato; blocco per import (un solo lotto alla volta, anche con doppio clic o due schede);
 * per ogni contenuto si ricontrolla al momento che sia ancora pubblicato e non modificato dopo l'import, e che
 * l'utente possa rimuoverlo (permesso `remove`). Dati personali mai nel log.
 */
SafeImportHttp::requireMethod('POST');
$startedAt = microtime(true);
$importId = (int)eZHTTPTool::instance()->postVariable('ImportID', 0);

$item = SQLIImportItem::fetch($importId);
if (!$item instanceof SQLIImportItem || $item->attribute('handler') !== SafeImportQueue::HANDLER
    || (int)$item->attribute('user_id') !== (int)eZUser::currentUserID()) {
    SafeImportLog::event('undo_rejected', ['import' => $importId, 'why' => 'not_found_or_not_owner']);
    SafeImportHttp::fail('undo_not_found', [], 404);
}
$options = $item->attribute('options');
$vid = (string)$options->attribute('validation_id');
$access = SafeImportAccess::authorize((int)$options->attribute('node_id'), (string)$options->attribute('class_identifier'));
if (!$access['ok']) {
    SafeImportLog::event('undo_rejected', ['import' => $importId, 'why' => $access['code']]);
    SafeImportHttp::fail($access['code'], [], $access['status']);
}
$config = $access['config'];
if (empty($config['UndoEnabled'])) {
    SafeImportLog::event('undo_rejected', ['import' => $importId, 'why' => 'undo_disabled']);
    SafeImportHttp::fail('undo_disabled', [], 403);
}
if (!ImportGuard::isValidValidationId($vid)) {
    SafeImportHttp::fail('undo_nothing', [], 404);
}
$state = SafeImportQueue::describe($item, $vid, $config);
if ($state['state'] === 'running' || $state['state'] === 'queued') {
    SafeImportHttp::fail('import_running', ['codice' => $importId], 409);
}

$db = eZDB::instance();
$db->begin();
try {
    // un solo lotto alla volta per import: doppio clic, due schede, riprova mentre il precedente lavora
    $rows = $db->arrayQuery("SELECT pg_try_advisory_xact_lock(hashtext('csvimport:undo:" . (int)$importId . "')) AS locked");
    if (empty($rows) || !in_array($rows[0]['locked'], ['t', true, 1, '1'], true)) {
        $db->rollback();
        SafeImportLog::event('undo_busy', ['import' => $importId]);
        SafeImportHttp::fail('undo_busy', [], 409);
    }

    // riletto DENTRO il blocco: un altro lotto può essere appena finito
    $result = SafeImportStore::loadResult($vid);
    if (!$result || empty($result['created_ids'])) {
        $db->rollback();
        SafeImportHttp::fail('undo_nothing', [], 404);
    }
    if (!empty($result['undone_at'])) {
        $db->rollback();
        SafeImportHttp::fail('undo_already', [], 409);
    }

    $finished = !empty($result['finished_at']) ? (int)$result['finished_at'] : (int)$item->attribute('requested_time');
    if (!isset($result['undo_queue'])) {
        if (!ImportUndo::canStart($finished, time(), (int)$config['UndoRetentionHours'])) {
            $db->rollback();
            SafeImportHttp::fail('undo_expired', [], 410);
        }
        $result['undo_queue'] = array_values(array_map('intval', $result['created_ids']));
        $result['undone_ids'] = [];
        $result['undo_left_ids'] = [];
        $result['undo_started_at'] = time();
        SafeImportLog::event('undo_start', ['import' => $importId, 'class' => $options->attribute('class_identifier'), 'total' => count($result['undo_queue'])]);
    }

    $split = ImportUndo::nextBatch($result['undo_queue'], (int)$config['UndoBatchSize']);
    $deadline = $startedAt + (int)$config['UndoBatchSeconds'];
    $processed = [];
    $removedNow = 0;
    foreach ($split['batch'] as $objectId) {
        if (!empty($processed) && microtime(true) > $deadline) {
            break; // tempo della richiesta esaurito: il resto al prossimo giro
        }
        $object = eZContentObject::fetch((int)$objectId);
        $exists = $object instanceof eZContentObject;
        $verdict = ImportUndo::classify(
            $exists,
            $exists && (int)$object->attribute('status') === eZContentObject::STATUS_PUBLISHED,
            $exists ? (int)$object->attribute('modified') : 0,
            $finished
        );
        if ($verdict === 'modified') {
            $result['undo_left_ids'][] = (int)$objectId;
        } elseif ($verdict === 'remove') {
            $action = ImportUndo::undoAction(SafeImportRemover::trash($objectId));
            if ($action === 'removed') {
                $result['undone_ids'][] = (int)$objectId;
                $removedNow++;
            } elseif ($action === 'left') {
                // permesso `remove` negato, oppure qualcuno ha aggiunto contenuti sotto: non si tocca
                $result['undo_left_ids'][] = (int)$objectId;
            }
        }
        $processed[] = (int)$objectId;
    }

    $result['undo_last_at'] = time(); // battito: finché è recente, nuovi controlli e conferme sulla pagina sono bloccati
    $result['undo_queue'] = array_values(array_diff($result['undo_queue'], $processed));
    $done = empty($result['undo_queue']);
    if ($done) {
        unset($result['undo_queue']);
        $result['undone_at'] = time();
        $result['undone_count'] = count($result['undone_ids']);
        $result['undone_left'] = count($result['undo_left_ids']);
    }
    SafeImportStore::saveResult($vid, $result);
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    SafeImportLog::error('exception', ['where' => 'undo', 'import' => $importId] + SafeImportLog::exceptionContext($e));
    SafeImportHttp::fail('unexpected', [], 500);
}

$total = (int)$result['created'];
$remaining = $done ? 0 : count($result['undo_queue']);
SafeImportLog::event($done ? 'undo_done' : 'undo_batch', [
    'import' => $importId,
    'processed' => count($processed),
    'removed_now' => $removedNow,
    'removed_total' => count($result['undone_ids']),
    'left' => count($result['undo_left_ids']),
    'remaining' => $remaining,
    'ms' => (int)round((microtime(true) - $startedAt) * 1000),
]);

$left = count($result['undo_left_ids']);
$names = [];
if ($done && $left > 0) {
    foreach (array_slice($result['undo_left_ids'], 0, 10) as $leftId) {
        $o = eZContentObject::fetch((int)$leftId);
        if ($o instanceof eZContentObject) {
            $names[] = $o->attribute('name');
        }
    }
}
SafeImportHttp::json([
    'ok' => true,
    'done' => $done,
    'total' => $total,
    'processed' => max(0, $total - $remaining),
    'removed' => count($result['undone_ids']),
    'remaining' => $remaining,
    'left' => $left,
    'left_names' => $names,
    'message' => !$done
        ? CsvImportMessages::text('undo_progress', ['fatti' => max(0, $total - $remaining), 'totale' => $total])
        : ($left > 0
            ? CsvImportMessages::text('undo_done_modified', ['rimossi' => count($result['undone_ids']), 'modificati' => $left]) . ' ' . implode(', ', $names)
            : CsvImportMessages::text('undo_done', ['rimossi' => count($result['undone_ids'])])),
]);
