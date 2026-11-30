<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_safe_import_log.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/SafeImportLog.php';

$l = json_decode(SafeImportLog::line('validate', ['rows' => 12, 'ms' => 40, 'class' => 'bando']), true);
check('evento', 'validate', $l['event']);
check('contesto scalare', [12, 40, 'bando'], [$l['rows'], $l['ms'], $l['class']]);
check('c\'è il timestamp', true, isset($l['t']) && strlen($l['t']) > 10);

// mai valori non scalari (oggetti, array annidati)
$l = json_decode(SafeImportLog::line('x', ['obj' => new stdClass(), 'nested' => [[1, 2], 'a'], 'ok' => 1]), true);
check('oggetto scartato', false, isset($l['obj']));
check('array annidato: solo gli scalari', ['a'], $l['nested']);

// stringhe troncate e senza caratteri di controllo (nessuna iniezione di righe nel log)
$l = json_decode(SafeImportLog::line('x', ['m' => str_repeat('a', 500) . "\nfinta riga di log"]), true);
check('stringa troncata a 200', 200, mb_strlen($l['m']));
$l = json_decode(SafeImportLog::line('x', ['m' => "a\nb\r\nc\x00d"]), true);
check('a capo e controlli neutralizzati', 'a b c d', $l['m']);
check('una sola riga', 1, count(explode("\n", SafeImportLog::line('x', ['m' => "a\nb"]))));

// eccezione: classe e messaggio, niente stack
$e = new RuntimeException("errore con riga\ndi troppo");
$c = SafeImportLog::exceptionContext($e);
check('eccezione: classe', 'RuntimeException', $c['exception']);
check('eccezione: messaggio senza a capo', 'errore con riga di troppo', $c['message']);

// UTF-8 conservato
$l = json_decode(SafeImportLog::line('x', ['m' => 'società è già']), true);
check('UTF-8', 'società è già', $l['m']);


// riga per lo standard error: prefisso fisso (Loki la distingue dal resto) e una sola riga
$e = SafeImportLog::stderrLine('undo_done', ['import' => 7, 'm' => "a\nb"]);
check('stderr: prefisso', true, strpos($e, 'csvimport_safe {') === 0);
check('stderr: una riga e a capo finale', 1, substr_count($e, "\n"));
check('stderr: dopo il prefisso è JSON', 'undo_done', json_decode(substr(rtrim($e), strlen('csvimport_safe ')), true)['event']);

done();
