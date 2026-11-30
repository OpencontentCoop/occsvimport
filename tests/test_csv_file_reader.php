<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_file_reader.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvFileReader.php';

$r = CsvFileReader::parse("Anno;Organizzazione;Percentuale\n2025;Alfa;10,5\n2024;Beta;3\n");
check('ok', true, $r['ok']);
check('intestazioni', ['Anno', 'Organizzazione', 'Percentuale'], $r['headers']);
check('numerazione tipo Excel (intestazione = riga 1)', [2, 3], array_keys($r['rows']));
check('celle', ['2025', 'Alfa', '10,5'], $r['rows'][2]);

// CRLF, CR e LF
foreach (["\r\n", "\r", "\n"] as $i => $nl) {
    $r = CsvFileReader::parse("A;B{$nl}1;2{$nl}3;4{$nl}");
    check("fine riga #$i", [2, 3], array_keys($r['rows']));
    check("fine riga #$i valori", ['3', '4'], $r['rows'][3]);
}

// BOM tolto (difesa in profondità)
$r = CsvFileReader::parse("\xEF\xBB\xBFAnno;B\n1;2\n");
check('BOM tolto dalla prima intestazione', 'Anno', $r['headers'][0]);

// celle quotate con ; virgolette e a capo
$r = CsvFileReader::parse("A;B\n\"x;y\";\"di \"\"cit\"\"\nriga2\"\n");
check('cella con ;', 'x;y', $r['rows'][2][0]);
check('cella con virgolette e a capo', "di \"cit\"\nriga2", $r['rows'][2][1]);

// la numerazione conta i record, non le righe fisiche
$r = CsvFileReader::parse("A;B\n\"a\nb\";1\n3;4\n");
check('record multiriga = una riga', [2, 3], array_keys($r['rows']));

// righe vuote: contano nella numerazione ma non compaiono
$r = CsvFileReader::parse("A;B\n1;2\n\n;\n  ;  \n5;6\n");
check('righe vuote saltate, numerazione stabile', [2, 6], array_keys($r['rows']));

// virgolette non chiuse
$r = CsvFileReader::parse("A;B\n\"1;2\n3;4\n");
check('virgolette dispari = malformato', false, $r['ok']);
check('codice', 'csv_malformed', $r['code']);

// solo intestazione / vuoto
check('solo intestazione: ok senza righe', [], CsvFileReader::parse("A;B\n")['rows']);
$e = CsvFileReader::parse('');
check('file vuoto', 'file_empty', $e['code']);
$e = CsvFileReader::parse("\n\n");
check('solo righe vuote', 'file_empty', $e['code']);

// intestazione normalizzata
check('normalizeHeader', 'percentuale di partecipazione', CsvFileReader::normalizeHeader('  Percentuale   di Partecipazione * '));
check('normalizeHeader accenti', 'società', CsvFileReader::normalizeHeader('SOCIETÀ'));
check('normalizeHeader nbsp', 'anno', CsvFileReader::normalizeHeader("\xc2\xa0Anno"));

// più celle dell'intestazione: restituite tutte, le controlla il validatore
$r = CsvFileReader::parse("A;B\n1;2;3\n");
check('celle in più restituite', ['1', '2', '3'], $r['rows'][2]);

// celle con solo spazi in una riga con altri valori restano
$r = CsvFileReader::parse("A;B\n1; \n");
check('cella spazi resta (il validatore la tratta come vuota)', [1 => ' '], [1 => $r['rows'][2][1]]);

// delimitatore diverso su richiesta
$r = CsvFileReader::parse("A,B\n1,2\n", ',');
check('delimitatore , su richiesta', ['1', '2'], $r['rows'][2]);


// ===== revisione finale: il file con gli errori segnati si può ricaricare senza alterare i dati
require_once __DIR__ . '/../classes/import/CsvImportMessages.php';
require_once __DIR__ . '/../classes/import/CsvImportReport.php';
check('apice di protezione tolto: telefono', '+39 0461 123456', CsvFileReader::unneutralize("'+39 0461 123456"));
check('apice di protezione tolto: formula', '=SOMMA(A1)', CsvFileReader::unneutralize("'=SOMMA(A1)"));
check('apice di protezione tolto: negativo', '-5', CsvFileReader::unneutralize("'-5"));
check('apice di protezione tolto: chiocciola', '@utente', CsvFileReader::unneutralize("'@utente"));
check('apice normale resta', "'Ndrangheta", CsvFileReader::unneutralize("'Ndrangheta"));
check('senza apice resta', 'Alfa', CsvFileReader::unneutralize('Alfa'));
check('solo apice resta', "'", CsvFileReader::unneutralize("'"));
$orig = ['+39 0461 123456', '=1+1', '-5', "'Ndrangheta", 'Alfa', '@x'];
$line = implode(';', array_map(function ($c) { return '"' . str_replace('"', '""', CsvImportReport::neutralize($c)) . '"'; }, $orig));
$back = CsvFileReader::parse("A;B;C;D;E;F\n" . $line . "\n");
check('andata e ritorno: celle identiche', $orig, $back['rows'][2]);

done();
