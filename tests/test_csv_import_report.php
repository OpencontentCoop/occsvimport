<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_import_report.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvImportMessages.php';
require __DIR__ . '/../classes/import/CsvImportReport.php';

$r = new CsvImportReport();
check('vuoto: nessun errore', false, $r->hasErrors());
$r->addWarning(0, 'Note interne', 'column_unknown', ['colonna' => 'Note interne']);
check('solo avviso: nessun errore', false, $r->hasErrors());
check('un avviso', 1, $r->warningCount());
$r->addError(4, 'Percentuale', 'required', ['riga' => 4, 'colonna' => 'Percentuale']);
$r->addError(7, 'Percentuale', 'number_invalid', ['riga' => 7, 'colonna' => 'Percentuale', 'valore' => '12a']);
check('con errori', true, $r->hasErrors());
check('conteggio errori', 2, $r->errorCount());
check('righe con errore', [4, 7], $r->errorRows());
$rows = $r->rows();
check('rows count', 3, count($rows));
check('messaggio riga 4', 'Riga 4 · Percentuale: è obbligatoria.', $rows[1]['message']);
check('livello', 'error', $rows[1]['level']);
check('codice', 'number_invalid', $rows[2]['code']);
check('riga/colonna', [7, 'Percentuale'], [$rows[2]['row'], $rows[2]['column']]);

// un errore file-level (riga 0)
$f = new CsvImportReport();
$f->addError(0, '', 'column_missing', ['colonna' => 'Anno']);
check('errore di file', true, $f->hasErrors());
check('file-level non è errore di riga', [], $f->errorRows());
check('messaggio file', 'Manca la colonna Anno. Usa il modello per avere le intestazioni giuste.', $f->rows()[0]['message']);

// CSV elenco errori: BOM, ;, intestazione
$csv = $r->toCsv();
check('BOM UTF-8', "\xEF\xBB\xBF", substr($csv, 0, 3));
check('intestazione', "riga;colonna;messaggio", preg_split('/\r?\n/', substr($csv, 3))[0]);
check('contiene riga 7', true, strpos($csv, '7;Percentuale;') !== false);

// File con colonna Esito
$headers = ['Anno', 'Organizzazione', 'Percentuale'];
$original = [
    2 => ['2025', 'Alfa', '10'],
    4 => ['2025', 'Beta', ''],
    7 => ['2025', 'Gamma', '12a'],
];
// avviso di file (riga 0): finisce sulla prima riga, non va perso
$wf = $r->toAnnotatedCsv($headers, $original);
check('avviso di file sulla prima riga', true, strpos(preg_split('/\r?\n/', substr($wf, 3))[1], 'non è prevista') !== false);
$r2 = new CsvImportReport();
$r2->addError(4, 'Percentuale', 'required', ['riga' => 4, 'colonna' => 'Percentuale']);
$r2->addError(7, 'Percentuale', 'number_invalid', ['riga' => 7, 'colonna' => 'Percentuale', 'valore' => '12a']);
$ann = $r2->toAnnotatedCsv($headers, $original);
$lines = preg_split('/\r?\n/', trim(substr($ann, 3)));
check('intestazione + Esito', 'Anno;Organizzazione;Percentuale;Esito', $lines[0]);
check('riga ok', '2025;Alfa;10;OK', $lines[1]);
check('riga 4 con messaggio', true, strpos($lines[2], 'è obbligatoria') !== false);
check('riga 7 con messaggio', true, strpos($lines[3], 'non è un numero') !== false);
check('4 righe totali', 4, count($lines));

// Più errori sulla stessa riga: tutti nella cella Esito
$m = new CsvImportReport();
$m->addError(2, 'A', 'required', ['riga' => 2, 'colonna' => 'A']);
$m->addError(2, 'B', 'required', ['riga' => 2, 'colonna' => 'B']);
$out = $m->toAnnotatedCsv(['A', 'B'], [2 => ['', '']]);
check('più errori nella stessa cella', true, strpos($out, 'Riga 2 · A: è obbligatoria. | Riga 2 · B: è obbligatoria.') !== false);

// Iniezione di formule (Excel) neutralizzata nei CSV generati
$inj = new CsvImportReport();
$inj->addError(2, 'A', 'number_invalid', ['riga' => 2, 'colonna' => 'A', 'valore' => '=HYPERLINK("http://x")']);
$o = $inj->toAnnotatedCsv(['A'], [2 => ['=1+1']]);
check('formula neutralizzata nella cella originale', true, strpos($o, "'=1+1") !== false);
check('nessuna cella inizia con =', false, (bool)preg_match('/(^|;|\n)"?=/', substr($o, 3)));
foreach (['+1', '-1', '@x', "\t=1"] as $v) {
    $o = (new CsvImportReport())->toAnnotatedCsv(['A'], [2 => [$v]]);
    check("neutralizzato $v", true, strpos($o, "'") !== false);
}
// numeri negativi legittimi restano numeri? Sono celle del redattore: neutralizzate comunque (solo nell'output di ritorno)

// caratteri speciali: punto e virgola, virgolette, a capo nelle celle
$o = (new CsvImportReport())->toAnnotatedCsv(['A'], [2 => ["a;b \"c\"\nd"]]);
check('virgolette raddoppiate e cella quotata', true, strpos($o, '"a;b ""c""' . "\nd" . '";OK') !== false);


// avvisi: se sono troppi se ne mostrano i primi N e una riga finale con quanti mancano
$w = [];
for ($i = 1; $i <= 5000; $i++) {
    $w[] = ['row' => 1, 'column' => 'c' . $i, 'code' => 'column_ignored', 'message' => 'm' . $i];
}
$cut = CsvImportReport::limitWarnings($w, 20);
check('avvisi: 20 + riga finale', 21, count($cut));
check('avvisi: i primi restano', 'm20', $cut[19]['message']);
check('avvisi: riga finale dice quanti mancano', '…e altri 4980 avvisi.', $cut[20]['message']);
check('avvisi: riga finale ha il codice', 'warnings_more', $cut[20]['code']);
check('avvisi: sotto il tetto restano tutti', 20, count(CsvImportReport::limitWarnings(array_slice($w, 0, 20), 20)));
check('avvisi: uno solo in più', '…e un altro avviso.', CsvImportReport::limitWarnings(array_slice($w, 0, 21), 20)[20]['message']);
check('avvisi: vuoti', [], CsvImportReport::limitWarnings([], 20));

done();
