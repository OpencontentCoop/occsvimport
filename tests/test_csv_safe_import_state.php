<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_safe_import_state.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvImportMessages.php';
require __DIR__ . '/../classes/import/SafeImportState.php';

$cfg = ['QueueAlertMinutes' => 15, 'StaleRunningMinutes' => 30, 'UndoRetentionHours' => 24];
$now = 1700000000;

function st(array $in)
{
    global $cfg, $now;
    $base = ['item_status' => 0, 'code' => 7, 'requested_time' => $GLOBALS['now'] - 60, 'now' => $now, 'result' => null,
        'heartbeat' => null, 'other_running' => false];

    return SafeImportState::derive(array_merge($base, $in), $cfg);
}

// ===== in coda
$s = st([]);
check('coda: stato', 'queued', $s['state']);
check('coda: non in ritardo', false, $s['delayed']);
check('coda: messaggio cron', 'In coda: partirà a breve (IMP-7).', $s['message']);
$s = st(['other_running' => true]);
check('coda con altro import in corso: lo dice (R5)', 'In coda: un altro caricamento è in corso sul sito, questo partirà al termine (IMP-7).', $s['message']);
$s = st(['requested_time' => $now - 16 * 60]);
check('coda oltre 15 minuti: in ritardo', true, $s['delayed']);
check('coda in ritardo: rimanda all\'assistenza', 'L\'importazione è in attesa da 16 minuti. Contatta l\'assistenza indicando IMP-7.', $s['message']);
check('coda esattamente 15 minuti: non ancora in ritardo', false, st(['requested_time' => $now - 15 * 60])['delayed']);

// ===== in corso
$res = ['expected' => 12, 'created' => 5, 'skipped' => 0, 'failed' => 0, 'aborted' => false];
$s = st(['item_status' => 1, 'result' => $res, 'heartbeat' => $now - 10]);
check('in corso', 'running', $s['state']);
check('in corso: messaggio con avanzamento', 'In corso: 5 contenuti su 12 (IMP-7).', $s['message']);
check('in corso: contenuti creati', 5, $s['created']);
$s = st(['item_status' => 1, 'result' => null, 'heartbeat' => null]);
check('in corso senza risultato ancora: ok', 'running', $s['state']);

// R3: import morto (nessun battito da oltre 30 minuti)
$s = st(['item_status' => 1, 'result' => $res, 'heartbeat' => $now - 31 * 60]);
check('in corso ma senza battito da 31 min: interrotto', 'interrupted', $s['state']);
check('interrotto: messaggio con creati su totale', true, strpos($s['message'], 'creati 5 contenuti su 12') !== false);
check('interrotto: non blocca più', false, $s['blocking']);
check('in corso recente: blocca', true, st(['item_status' => 1, 'result' => $res, 'heartbeat' => $now - 5])['blocking']);
$s = st(['item_status' => 1, 'result' => null, 'heartbeat' => null, 'requested_time' => $now - 31 * 60]);
check('in corso senza battito e richiesto da 31 min: interrotto', 'interrupted', $s['state']);
check('in coda blocca', true, st([])['blocking']);

// ===== completato
$ok = ['expected' => 12, 'created' => 12, 'skipped' => 0, 'failed' => 0, 'aborted' => false];
$s = st(['item_status' => 3, 'result' => $ok]);
check('completato', 'completed', $s['state']);
check('completato: messaggio', 'Completato: creati 12 contenuti (IMP-7).', $s['message']);
check('completato: non blocca', false, $s['blocking']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['created' => 10, 'skipped' => 2])]);
check('completato con saltati', 'Completato: creati 10 contenuti, 2 già presenti e saltati (IMP-7).', $s['message']);
check('completato: annullabile', true, $s['undo_available']);

// R2: la factory dice COMPLETED anche se una riga è fallita
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['created' => 7, 'failed' => 1, 'aborted' => true, 'abort_code' => 'unexpected'])]);
check('COMPLETED ma con riga fallita: interrotto, non completato', 'interrupted', $s['state']);
check('interrotto: messaggio del catalogo', 'L\'importazione si è interrotta: creati 7 contenuti su 12. Ricarica lo stesso file: le righe già create verranno riconosciute e saltate. Se si ripete, contatta l\'assistenza indicando IMP-7.', $s['message']);
check('interrotto: annullabile (ha creato contenuti)', true, $s['undo_available']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['created' => 9])]);
check('COMPLETED ma creati+saltati < attesi: interrotto', 'interrupted', $s['state']);
$s = st(['item_status' => 3, 'result' => null]);
check('COMPLETED senza risultato: non si può dire completato', 'interrupted', $s['state']);

// rivalidazione fallita: nulla scritto
$rej = ['expected' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'aborted' => true, 'abort_code' => 'data_changed', 'abort_params' => ['motivo' => 'l\'ufficio «Alfa» non esiste più']];
$s = st(['item_status' => 3, 'result' => $rej]);
check('rifiutato: stato', 'rejected', $s['state']);
check('rifiutato: messaggio', 'Non è stato importato nulla: nel frattempo l\'ufficio «Alfa» non esiste più. Ricontrolla il file.', $s['message']);
check('rifiutato: niente da annullare', false, $s['undo_available']);
$s = st(['item_status' => 3, 'result' => ['expected' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'aborted' => true, 'abort_code' => 'permission_revoked']]);
check('permesso revocato', 'Non è stato importato nulla: nel frattempo il tuo permesso di creare questi contenuti è stato tolto.', $s['message']);

// tutto già presente (es. riconferma dopo interruzione completata a mano)
$s = st(['item_status' => 3, 'result' => ['expected' => 0, 'created' => 0, 'skipped' => 0, 'failed' => 0, 'aborted' => false]]);
check('nulla da creare: completato con 0', 'completed', $s['state']);
check('nulla da creare: non annullabile', false, $s['undo_available']);

// ===== fallito / interrotto dal sistema
$s = st(['item_status' => 2, 'result' => null]);
check('fallito senza nulla creato', 'failed', $s['state']);
check('fallito: messaggio generico', true, strpos($s['message'], 'errore imprevisto') !== false);
$s = st(['item_status' => 2, 'result' => array_merge($ok, ['created' => 3])]);
check('fallito dopo aver creato: interrotto', 'interrupted', $s['state']);
check('annullato dal sistema', 'interrupted', st(['item_status' => 4, 'result' => array_merge($ok, ['created' => 2])])['state']);
check('interrotto dal sistema (5)', 'interrupted', st(['item_status' => 5, 'result' => array_merge($ok, ['created' => 2])])['state']);

// ===== annullamento (D9): 24 ore dal completamento
$done = array_merge($ok, ['finished_at' => $now - 23 * 3600]);
check('annullabile entro 24 ore', true, st(['item_status' => 3, 'result' => $done])['undo_available']);
$old = array_merge($ok, ['finished_at' => $now - 25 * 3600]);
$s = st(['item_status' => 3, 'result' => $old]);
check('oltre 24 ore: non annullabile', false, $s['undo_available']);
check('oltre 24 ore: lo dice', true, $s['undo_expired']);
check('già annullato: non più annullabile', false, st(['item_status' => 3, 'result' => array_merge($ok, ['undone_at' => $now - 100, 'finished_at' => $now - 200])])['undo_available']);
check('stato annullato', 'undone', st(['item_status' => 3, 'result' => array_merge($ok, ['undone_at' => $now - 100, 'finished_at' => $now - 200])])['state']);

// annullamento parziale: il pulsante sparisce e il messaggio dice cosa è rimasto
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['undone_at' => $now - 5, 'finished_at' => $now - 50, 'undone_count' => 11, 'undone_left' => 1])]);
check('annullato parziale: stato', 'undone', $s['state']);
check('annullato parziale: non più annullabile', false, $s['undo_available']);
check('annullato parziale: messaggio', 'Annullato: 11 contenuti nel cestino. 1 contenuto è stato modificato dopo l\'importazione e non è stato toccato.', $s['message']);

// annullamento iniziato e non finito: si può riprendere
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['finished_at' => $now - 50, 'undo_queue' => [1, 2, 3], 'undone_ids' => [4, 5, 6, 7, 8, 9, 10, 11, 12]])]);
check('annullamento a metà: stato', 'undoing', $s['state']);
check('annullamento a metà: riprendibile', true, $s['undo_available']);
check('annullamento a metà: avanzamento', ['done' => 9, 'total' => 12], $s['undo_progress']);
check('annullamento a metà: messaggio', 'Spostamento nel cestino in corso: 9 contenuti su 12.', $s['message']);
check('annullamento a metà senza battito registrato: non blocca', false, $s['blocking']);
// annullamento in corso con attività recente: blocca nuovi controlli/conferme sulla stessa pagina e classe
$undoing = ['finished_at' => $now - 900, 'undo_queue' => [1, 2, 3], 'undone_ids' => [4, 5], 'undo_started_at' => $now - 600];
$s = st(['item_status' => 3, 'result' => array_merge($ok, $undoing, ['undo_last_at' => $now - 20])]);
check('annullamento attivo: stato', 'undoing', $s['state']);
check('annullamento attivo (20 s fa): blocca', true, $s['blocking']);
check('annullamento attivo: resta riprendibile', true, $s['undo_available']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, $undoing, ['undo_last_at' => $now - 30 * 60])]);
check('annullamento fermo da 30 minuti esatti: ancora bloccante', true, $s['blocking']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, $undoing, ['undo_last_at' => $now - 30 * 60 - 1])]);
check('annullamento fermo da oltre 30 minuti: non blocca più', false, $s['blocking']);
check('annullamento fermo da oltre 30 minuti: si può riprendere', true, $s['undo_available']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, $undoing, ['undo_last_at' => null])]);
check('annullamento: senza battito usa l\'avvio', 'undoing', $s['state']);
check('annullamento avviato 10 minuti fa, nessun lotto ancora registrato: blocca', true, $s['blocking']);
$s = st(['item_status' => 3, 'result' => array_merge($ok, ['finished_at' => $now - 50, 'undo_queue' => [1], 'undone_at' => $now])]);
check('annullamento finito: la coda vuota/obsoleta non conta', 'undone', $s['state']);


// annullamento spento da configurazione: mai disponibile, né dopo un import né a metà
$off = array_merge($cfg, ['UndoEnabled' => false]);
$base = ['item_status' => 3, 'code' => 7, 'requested_time' => $now - 60, 'now' => $now, 'heartbeat' => null, 'other_running' => false];
$s = SafeImportState::derive(array_merge($base, ['result' => array_merge($ok, ['finished_at' => $now - 50])]), $off);
check('annullamento spento: completato', 'completed', $s['state']);
check('annullamento spento: non disponibile', false, $s['undo_available']);
check('annullamento spento: non risulta scaduto', false, $s['undo_expired']);
$s = SafeImportState::derive(array_merge($base, ['result' => array_merge($ok, ['finished_at' => $now - 50, 'undo_queue' => [1], 'undone_ids' => [2], 'undo_last_at' => $now - 5])]), $off);
check('annullamento spento, coda rimasta: non riprendibile', false, $s['undo_available']);
$s = SafeImportState::derive(array_merge($base, ['result' => array_merge($ok, ['finished_at' => $now - 50])]), array_merge($cfg, ['UndoEnabled' => true]));
check('annullamento acceso esplicito: disponibile', true, $s['undo_available']);

done();
