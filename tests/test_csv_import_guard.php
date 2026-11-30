<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_import_guard.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvImportMessages.php';
require __DIR__ . '/../classes/import/ImportGuard.php';
require __DIR__ . '/../classes/import/SafeImportConfig.php';

$MB = 1048576;
$exp = 'partecipazione_societaria.csv';

// ===== righe
check('500 righe ok', true, ImportGuard::checkRowCount(500, 500)['ok']);
$r = ImportGuard::checkRowCount(501, 500);
check('501 righe rifiutate', 'too_many_rows', $r['code']);
check('501: parametri', ['righe' => 501, 'massimo' => 500], $r['params']);
check('0 righe', 'file_empty', ImportGuard::checkRowCount(0, 500)['code']);
check('1 riga ok', true, ImportGuard::checkRowCount(1, 500)['ok']);

// ===== codifica
$r = ImportGuard::checkEncoding("Anno;Societ\xc3\xa0\n1;2\n");
check('UTF-8 ok', true, $r['ok']);
check('UTF-8: testo', "Anno;Societ\xc3\xa0\n1;2\n", $r['text']);
$r = ImportGuard::checkEncoding("\xEF\xBB\xBFAnno;B\n");
check('BOM rimosso e accettato', 'Anno;B' . "\n", $r['text']);
check('BOM: ok', true, $r['ok']);
check('Windows-1252 rifiutato', 'encoding_not_utf8', ImportGuard::checkEncoding("Anno;Societ\xe0\n")['code']);
check('UTF-16 LE rifiutato', 'encoding_not_utf8', ImportGuard::checkEncoding("\xFF\xFEA\0n\0n\0o\0")['code']);
check('UTF-16 BE rifiutato', 'encoding_not_utf8', ImportGuard::checkEncoding("\xFE\xFF\0A\0n")['code']);
check('byte nullo rifiutato', 'encoding_not_utf8', ImportGuard::checkEncoding("Anno;B\n1;\0\n")['code']);
check('vuoto: ok (lo gestisce il lettore)', true, ImportGuard::checkEncoding('')['ok']);

// ===== separatore
check('; ok', true, ImportGuard::checkDelimiter('Anno;Organizzazione;Percentuale')['ok']);
check(', rifiutato', 'delimiter_wrong', ImportGuard::checkDelimiter('Anno,Organizzazione,Percentuale')['code']);
check('tab rifiutato', 'delimiter_wrong', ImportGuard::checkDelimiter("Anno\tOrganizzazione")['code']);
check('una sola colonna ok (lo dirà il validatore)', true, ImportGuard::checkDelimiter('Anno')['ok']);
check('; con virgola nel nome ok', true, ImportGuard::checkDelimiter('Anno;Nome, cognome')['ok']);
check('firstLine salta righe vuote', 'Anno;B', ImportGuard::firstLine("\n\r\n  \nAnno;B\n1;2"));
check('firstLine su testo vuoto', '', ImportGuard::firstLine(''));

// ===== scadenza
$t = 1700000000;
check('59 minuti: non scaduto', false, ImportGuard::isExpired($t, $t + 59 * 60, 60));
check('60 minuti esatti: non scaduto', false, ImportGuard::isExpired($t, $t + 60 * 60, 60));
check('61 minuti: scaduto', true, ImportGuard::isExpired($t, $t + 61 * 60, 60));
check('orologio indietro: non scaduto', false, ImportGuard::isExpired($t, $t - 100, 60));

// ===== identificatore di validazione (finisce in un percorso: niente traversal)
$id = ImportGuard::newValidationId();
check('id 32 esadecimali', 1, preg_match('/^[a-f0-9]{32}$/', $id));
check('id diversi', false, $id === ImportGuard::newValidationId());
check('id valido', true, ImportGuard::isValidValidationId($id));
foreach (['', '../x', str_repeat('a', 31), str_repeat('a', 33), str_repeat('G', 32), "abc\n", str_repeat('A', 32), '../../etc/passwd'] as $bad) {
    check('id non valido ' . json_encode($bad), false, ImportGuard::isValidValidationId($bad));
}

// ===== stato di validazione (D11): chi può confermare
$now = 1700000000;
$rec = ['id' => $id, 'user_id' => 14, 'node_id' => 5, 'class' => 'x', 'hash' => hash('sha256', 'abc'), 'created' => $now - 600, 'errors' => 0];
check('conferma valida', ['ok' => true, 'code' => null], ImportGuard::checkValidation($rec, 14, hash('sha256', 'abc'), $now, 60));
check('utente diverso: come se non esistesse', 'validation_not_found', ImportGuard::checkValidation($rec, 15, hash('sha256', 'abc'), $now, 60)['code']);
check('scaduta', 'validation_expired', ImportGuard::checkValidation($rec, 14, hash('sha256', 'abc'), $now + 3600, 60)['code']);
check('hash diverso (file manomesso)', 'validation_not_found', ImportGuard::checkValidation($rec, 14, hash('sha256', 'xyz'), $now, 60)['code']);
check('con errori', 'validation_has_errors', ImportGuard::checkValidation(array_merge($rec, ['errors' => 2]), 14, hash('sha256', 'abc'), $now, 60)['code']);
check('record mancante', 'validation_not_found', ImportGuard::checkValidation(null, 14, 'x', $now, 60)['code']);
check('record incompleto', 'validation_not_found', ImportGuard::checkValidation(['id' => $id], 14, 'x', $now, 60)['code']);

// ===== configurazione
$c = SafeImportConfig::normalize([]);
check('default MaxRows', 2000, $c['MaxRows']);
check('default UndoBatchSize', 50, $c['UndoBatchSize']);
check('default UndoBatchSeconds', 15, $c['UndoBatchSeconds']);
check('default MaxPendingValidations', 3, $c['MaxPendingValidations']);
check('default MaxFileSizeBytes', 5242880, $c['MaxFileSizeBytes']);
check('default RetentionMinutes', 60, $c['RetentionMinutes']);
check('default UndoRetentionHours: 24 ore', 24, $c['UndoRetentionHours']);
check('la vecchia chiave in giorni non esiste più', false, isset($c['UndoRetentionDays']));
check('default QueueAlertMinutes', 15, $c['QueueAlertMinutes']);
check('default StaleRunningMinutes', 30, $c['StaleRunningMinutes']);
check('default nessuna classe', [], $c['EnabledClasses']);
check('default nessuna chiave', [], $c['ImportKey']);
$c = SafeImportConfig::normalize(['MaxRows' => '100', 'EnabledClasses' => ['a', ' b ', ''], 'ImportKey' => ['a' => 'anno, organizzazione ', 'b' => '']]);
check('MaxRows da stringa', 100, $c['MaxRows']);
check('classi ripulite', ['a', 'b'], $c['EnabledClasses']);
check('chiave ripulita', ['anno', 'organizzazione'], $c['ImportKey']['a']);
check('chiave vuota scartata', false, isset($c['ImportKey']['b']));
foreach (['0', '-5', 'abc', ''] as $bad) {
    check("MaxRows non valido $bad: default", 2000, SafeImportConfig::normalize(['MaxRows' => $bad])['MaxRows']);
}
check('classe senza chiave non è abilitata', false, SafeImportConfig::isEnabled(SafeImportConfig::normalize(['EnabledClasses' => ['a']]), 'a'));
check('classe con chiave è abilitata', true, SafeImportConfig::isEnabled(SafeImportConfig::normalize(['EnabledClasses' => ['a'], 'ImportKey' => ['a' => 'x']]), 'a'));
check('classe non elencata non è abilitata', false, SafeImportConfig::isEnabled(SafeImportConfig::normalize(['EnabledClasses' => ['a'], 'ImportKey' => ['a' => 'x', 'b' => 'y']]), 'b'));


// ===== revisione finale: doppia conferma (il record riletto dentro il blocco)
check('mai confermato: nessun conflitto', null, ImportGuard::confirmedConflict(['id' => 'x', 'user_id' => 1]));
check('già confermato con import: rimanda al codice', ['code' => 'import_running', 'params' => ['codice' => 42]], ImportGuard::confirmedConflict(['confirmed_at' => 1700000000, 'import_id' => 42]));
check('già confermato, import non ancora noto', ['code' => 'import_running_now', 'params' => []], ImportGuard::confirmedConflict(['confirmed_at' => 1700000000]));
check('record sparito nel frattempo', ['code' => 'validation_not_found', 'params' => []], ImportGuard::confirmedConflict(null));

// ===== revisione finale: upload rifiutato da PHP (limiti del server) con messaggio giusto
check('nessun errore', ['ok' => true], ImportGuard::checkUpload(['error' => 0], 1000, true));
check('nessun file inviato: tocca all\'altra sorgente', ['ok' => true], ImportGuard::checkUpload(['error' => 4], 1000, true));
check('file assente dal form', ['ok' => true], ImportGuard::checkUpload(null, 1000, true));
check('oltre upload_max_filesize', ['ok' => false, 'code' => 'file_too_big'], ImportGuard::checkUpload(['error' => 1], 1000, true));
check('oltre MAX_FILE_SIZE del form', ['ok' => false, 'code' => 'file_too_big'], ImportGuard::checkUpload(['error' => 2], 1000, true));
check('caricamento interrotto', ['ok' => false, 'code' => 'upload_failed'], ImportGuard::checkUpload(['error' => 3], 1000, true));
check('cartella temporanea mancante', ['ok' => false, 'code' => 'upload_failed'], ImportGuard::checkUpload(['error' => 6], 1000, true));
check('scrittura su disco fallita', ['ok' => false, 'code' => 'upload_failed'], ImportGuard::checkUpload(['error' => 7], 1000, true));
check('oltre post_max_size: PHP svuota tutto', ['ok' => false, 'code' => 'file_too_big'], ImportGuard::checkUpload(null, 99000000, false));
check('POST vuoto con corpo piccolo non è un file troppo grande', ['ok' => true], ImportGuard::checkUpload(null, 0, false));
check('limiti ini: 2M', 2097152, ImportGuard::iniBytes('2M'));
check('limiti ini: 512K', 524288, ImportGuard::iniBytes('512K'));
check('limiti ini: 1G', 1073741824, ImportGuard::iniBytes('1G'));
check('limiti ini: byte', 8388608, ImportGuard::iniBytes('8388608'));
check('limiti ini: minuscole e spazi', 2097152, ImportGuard::iniBytes(' 2m '));
check('limiti ini: 0 = nessun limite', null, ImportGuard::iniBytes('0'));
check('limiti ini: -1 = nessun limite', null, ImportGuard::iniBytes('-1'));
check('limiti ini: vuoto = nessun limite', null, ImportGuard::iniBytes(''));
check('limite effettivo: vince il più basso', 2097152, ImportGuard::effectiveMax(5242880, 2097152, 8388608));
check('limite effettivo: nessun limite php', 5242880, ImportGuard::effectiveMax(5242880, null, null));
check('limite effettivo: config più bassa', 1048576, ImportGuard::effectiveMax(1048576, 8388608, 8388608));


// nodo: solo cifre (niente '4346 OR 1=1', niente esponenti, niente segni)
check('nodo: numero', 4346, ImportGuard::parseNodeId('4346'));
check('nodo: numero con spazi ai lati', 4346, ImportGuard::parseNodeId(' 4346 '));
check('nodo: intero PHP', 4346, ImportGuard::parseNodeId(4346));
foreach (['4346 OR 1=1', '4346;', '-5', '+5', '1e3', '4.5', '0x1A', '', 'abc', '0', '00', '99999999999999999999', null, [], ['1']] as $bad) {
    check('nodo non valido: ' . json_encode($bad), null, ImportGuard::parseNodeId($bad));
}
check('nodo mancante (0 di default dei GET) è non valido', null, ImportGuard::parseNodeId(0));


// annullamento attivabile: acceso di default, si spegne solo con un valore esplicito
check('UndoEnabled: default acceso', true, SafeImportConfig::normalize([])['UndoEnabled']);
foreach (['false', 'False', ' disabled ', '0', 'no', 'off', false, 0] as $off) {
    check('UndoEnabled spento con ' . json_encode($off), false, SafeImportConfig::normalize(['UndoEnabled' => $off])['UndoEnabled']);
}
foreach (['true', 'enabled', '1', 'boh', '', true] as $on) {
    check('UndoEnabled acceso con ' . json_encode($on), true, SafeImportConfig::normalize(['UndoEnabled' => $on])['UndoEnabled']);
}

done();
