<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_import_messages.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvImportMessages.php';

// segnaposto sostituiti
check('sostituzione', 'Riga 4 · Percentuale: è obbligatoria.', CsvImportMessages::text('required', ['riga' => 4, 'colonna' => 'Percentuale']));
check('sostituzione valore', 'Riga 7 · Anno: «12a» non è un numero. Si accettano 12,5 e 12.5.', CsvImportMessages::text('number_invalid', ['riga' => 7, 'colonna' => 'Anno', 'valore' => '12a']));
check('codice sconosciuto non è vuoto', true, strlen(CsvImportMessages::text('boh')) > 10);
check('has', true, CsvImportMessages::has('required'));
check('has no', false, CsvImportMessages::has('boh'));

// plurali
check('1 completato', 'Completato: creato 1 contenuto (IMP-3).', CsvImportMessages::text('completed', ['creati' => 1, 'codice' => 3]));
check('12 completati', 'Completato: creati 12 contenuti (IMP-3).', CsvImportMessages::text('completed', ['creati' => 12, 'codice' => 3]));
check('0 completati', 'Completato: creati 0 contenuti (IMP-3).', CsvImportMessages::text('completed', ['creati' => 0, 'codice' => 3]));
check('annulla: 1 modificato', 'Annullato: 1 contenuto nel cestino. 1 contenuto è stato modificato dopo l\'importazione e non è stato toccato.', CsvImportMessages::text('undo_done_modified', ['rimossi' => 1, 'modificati' => 1]));
check('annulla: 3 e 2', 'Annullato: 3 contenuti nel cestino. 2 contenuti sono stati modificati dopo l\'importazione e non sono stati toccati.', CsvImportMessages::text('undo_done_modified', ['rimossi' => 3, 'modificati' => 2]));
check('conferma annulla 1', 'Verrà spostato nel cestino 1 contenuto creato da IMP-9. Continuare?', CsvImportMessages::text('undo_confirm', ['quanti' => 1, 'codice' => 9]));
check('saltati 1', 'Completato: creati 2 contenuti, 1 già presente e saltato (IMP-3).', CsvImportMessages::text('completed_skipped', ['creati' => 2, 'saltati' => 1, 'codice' => 3]));

// un valore con graffe non innesca sostituzioni a catena
check('niente sostituzione ricorsiva', 'Riga 1 · {riga}: è obbligatoria.', CsvImportMessages::text('required', ['riga' => 1, 'colonna' => '{riga}']));

// Nessun testo con gergo tecnico o inglese
$forbidden = ['relazione', 'attributo', 'remote', 'validation', 'error', 'invalid', 'node', 'object', 'import', 'upload', 'file name', 'required'];
foreach (CsvImportMessages::codes() as $code) {
    $t = mb_strtolower(CsvImportMessages::template($code));
    foreach ($forbidden as $w) {
        // parola intera: "errori" (italiano) non è "error"
        check("$code non contiene '$w'", 0, preg_match('/\b' . preg_quote($w, '/') . '\b/u', $t));
    }
    check("$code non vuoto", true, trim($t) !== '');
    // ogni segnaposto è del tipo {nome}
    $plain = preg_replace('/\{plurale:[a-z]+:[^:}]*:[^}]*\}/', '', $t); // i plurali hanno una sintassi propria
    check("$code segnaposto ben formati", 0, preg_match_all('/\{[^a-z]/', $plain) + preg_match_all('/\{[a-z]+(?!\})[^a-z}]/', $plain));
    check("$code plurali ben formati", 0, preg_match_all('/\{plurale/', $plain));
}

// Ogni codice usato dal codice di import ha un testo: scansione dei sorgenti
$used = [];
foreach (glob(__DIR__ . '/../classes/import/*.php') as $file) {
    $src = file_get_contents($file);
    if (preg_match_all("/fail\\(\\s*'([a-z_]+)'/", $src, $m)) {
        $used = array_merge($used, $m[1]);
    }
    if (preg_match_all("/add(?:Error|Warning)\\(\\s*[^,]+,\\s*[^,]+,\\s*'([a-z_]+)'/", $src, $m)) {
        $used = array_merge($used, $m[1]);
    }
    if (preg_match_all("/'code'\\s*=>\\s*'([a-z_]+)'/", $src, $m)) {
        $used = array_merge($used, $m[1]);
    }
}
foreach (array_unique($used) as $code) {
    check("codice usato '$code' ha un testo", true, CsvImportMessages::has($code));
}
check('scansione trova codici', true, count(array_unique($used)) > 5);


// annullamento in corso, HTML al posto del CSV, avvisi in eccesso, nodo non valido
check('annullamento in corso: messaggio', 'Un annullamento è ancora in corso su questa pagina (IMP-12). Attendi che finisca prima di caricare un nuovo file.', CsvImportMessages::text('undo_running', ['codice' => 12]));
check('file HTML: messaggio', 'Il file non sembra un CSV: sembra una pagina web. Esporta di nuovo i dati in formato CSV.', CsvImportMessages::text('file_is_html'));
check('avvisi in più: 1', '…e un altro avviso.', CsvImportMessages::text('warnings_more', ['altri' => 1]));
check('avvisi in più: 4980', '…e altri 4980 avvisi.', CsvImportMessages::text('warnings_more', ['altri' => 4980]));
check('nodo non valido', 'La richiesta non è valida: ricarica la pagina e riprova.', CsvImportMessages::text('node_invalid'));


check('annullamento non attivo: messaggio', 'L\'annullamento non è attivo su questo sito. Per togliere i contenuti creati usa la gestione dei contenuti.', CsvImportMessages::text('undo_disabled'));

done();
