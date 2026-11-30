<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_safe_import_source.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvImportMessages.php';
require __DIR__ . '/../classes/import/SafeImportSource.php';

$id = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcd';

// ===== link Google Fogli -> url di esportazione (host fisso, niente SSRF)
$r = SafeImportSource::parseSheetUrl("https://docs.google.com/spreadsheets/d/$id/edit#gid=0");
check('link valido', true, $r['ok']);
check('export con gid', "https://docs.google.com/spreadsheets/d/$id/export?format=csv&gid=0", $r['exportUrl']);
check('senza gid: nessun gid', "https://docs.google.com/spreadsheets/d/$id/export?format=csv", SafeImportSource::parseSheetUrl("https://docs.google.com/spreadsheets/d/$id/edit")['exportUrl']);
check('gid nella query', "https://docs.google.com/spreadsheets/d/$id/export?format=csv&gid=123", SafeImportSource::parseSheetUrl("https://docs.google.com/spreadsheets/d/$id/edit?usp=sharing&gid=123")['exportUrl']);
check('link con spazi attorno', true, SafeImportSource::parseSheetUrl("  https://docs.google.com/spreadsheets/d/$id/edit  ")['ok']);
check('senza /edit', true, SafeImportSource::parseSheetUrl("https://docs.google.com/spreadsheets/d/$id")['ok']);

foreach ([
    'http://docs.google.com/spreadsheets/d/' . $id . '/edit',
    'https://docs.google.com.evil.example/spreadsheets/d/' . $id . '/edit',
    'https://evil.example/https://docs.google.com/spreadsheets/d/' . $id,
    'https://docs.google.com@evil.example/spreadsheets/d/' . $id,
    'https://drive.google.com/file/d/' . $id . '/view',
    'https://docs.google.com/document/d/' . $id . '/edit',
    'https://docs.google.com/spreadsheets/d/corto/edit',
    'https://docs.google.com/spreadsheets/d/' . $id . "/edit\nHost: evil",
    'file:///etc/passwd',
    'javascript:alert(1)',
    'https://localhost/spreadsheets/d/' . $id,
    'https://169.254.169.254/spreadsheets/d/' . $id,
    '',
] as $bad) {
    $r = SafeImportSource::parseSheetUrl($bad);
    check('link rifiutato: ' . json_encode($bad), 'sheet_url_invalid', $r['code']);
}
check('gid non numerico ignorato (niente iniezione)', "https://docs.google.com/spreadsheets/d/$id/export?format=csv", SafeImportSource::parseSheetUrl("https://docs.google.com/spreadsheets/d/$id/edit?gid=1%26x=2")['exportUrl']);

// ===== host ammessi per i redirect dell'esportazione
foreach (['docs.google.com', 'doc-0k-9c-sheets.googleusercontent.com', 'DOCS.GOOGLE.COM'] as $h) {
    check("host ammesso $h", true, SafeImportSource::isAllowedHost($h));
}
foreach (['evil.example', 'docs.google.com.evil.example', 'googleusercontent.com.evil.example', 'xgoogleusercontent.com', '127.0.0.1', 'localhost', '', 'accounts.google.com'] as $h) {
    check("host rifiutato $h", false, SafeImportSource::isAllowedHost($h));
}

// ===== riconoscimento zip / csv
check('zip riconosciuto', true, SafeImportSource::looksLikeZip("PK\x03\x04abcd"));
check('csv non è zip', false, SafeImportSource::looksLikeZip("Anno;B\n1;2"));
check('zip vuoto (PK\\x05\\x06)', true, SafeImportSource::looksLikeZip("PK\x05\x06" . str_repeat("\0", 18)));
check('html non è un csv (pagina di login di Google)', true, SafeImportSource::looksLikeHtml("<!DOCTYPE html><html>"));
check('html con spazi iniziali', true, SafeImportSource::looksLikeHtml("  \n<html lang=\"it\">"));
check('csv con < nelle celle non è html', false, SafeImportSource::looksLikeHtml("Anno;Nota\n2025;<b>x</b>\n"));


// ===== Google Fogli esporta il CSV con la VIRGOLA: si porta al formato del resto del flusso (punto e virgola)
check('virgola -> punto e virgola', "A;B;C\n1;2;3\n", SafeImportSource::commaToSemicolon("A,B,C\n1,2,3\n"));
check('BOM tolto', "A;B\n1;2\n", SafeImportSource::commaToSemicolon("\xEF\xBB\xBFA,B\n1,2\n"));
check('virgola dentro una cella tra virgolette resta nella cella', "A;B\n\"x, y\";2\n", SafeImportSource::commaToSemicolon("A,B\n\"x, y\",2\n"));
check('punto e virgola dentro una cella viene protetto', "A;B\n\"x; y\";2\n", SafeImportSource::commaToSemicolon("A,B\n\"x; y\",2\n"));
check('virgolette doppie dentro la cella', "A;B\n\"dice \"\"ciao\"\"\";2\n", SafeImportSource::commaToSemicolon("A,B\n\"dice \"\"ciao\"\"\",2\n"));
check('a capo dentro la cella resta', "A;B\n\"riga1\nriga2\";2\n", SafeImportSource::commaToSemicolon("A,B\n\"riga1\nriga2\",2\n"));
check('celle vuote', "A;B;C\n1;;3\n", SafeImportSource::commaToSemicolon("A,B,C\n1,,3\n"));
check('CRLF', "A;B\n1;2\n", SafeImportSource::commaToSemicolon("A,B\r\n1,2\r\n"));
check('vuoto resta vuoto', '', SafeImportSource::commaToSemicolon(''));
check('accenti intatti', "Città;Sì\nBolzano;sì\n", SafeImportSource::commaToSemicolon("Città,Sì\nBolzano,sì\n"));

done();
