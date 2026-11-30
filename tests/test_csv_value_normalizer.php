<?php
/**
 * Run (nel container, PHP 7.4): php extension/occsvimport/tests/test_csv_value_normalizer.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvValueNormalizer.php';

function n($raw, $int = false) { return CsvValueNormalizer::number($raw, $int); }

// --- numeri
check('12,5 float', ['ok' => true, 'value' => '12.5', 'code' => null, 'params' => []], n('12,5'));
check('12.5 float', '12.5', n('12.5')['value']);
check('12.50 canonico', '12.5', n('12.50')['value']);
check('+12 intero canonico', '12', n('+12', true)['value']);
check('007 intero canonico', '7', n('007', true)['value']);
check('-3,5', '-3.5', n('-3,5')['value']);
check('-0 diventa 0', '0', n('-0', true)['value']);
check('0,50', '0.5', n('0,50')['value']);
check('migliaia 1.250,5 errore', 'number_invalid', n('1.250,5')['code']);
check('migliaia 1,250.5 errore', 'number_invalid', n('1,250.5')['code']);
check('12a errore', 'number_invalid', n('12a')['code']);
check('solo virgola errore', 'number_invalid', n(',')['code']);
check('12,5 come intero errore', 'integer_required', n('12,5', true)['code']);
check('2025,5 come intero errore', 'integer_required', n('2025,5', true)['code']);
check('12,0 come intero errore (rigoroso)', 'integer_required', n('12,0', true)['code']);
check('vuoto ok', ['ok' => true, 'value' => '', 'code' => null, 'params' => []], n(''));
check('solo spazi ok vuoto', '', n("   ")['value']);
check('spazi attorno ok', '12.5', n(' 12,5 ')['value']);
check('troppo grande', 'number_too_big', n('99999999999999999999', true)['code']);
check('notazione scientifica errore', 'number_invalid', n('1e3')['code']);
check('virgola doppia errore', 'number_invalid', n('1,2,3')['code']);
check('valore nei params', ['valore' => '12a'], n('12a')['params']);
check('1.250 ambiguo (migliaia?)', 'number_ambiguous', n('1.250')['code']);
check('1,250 ambiguo', 'number_ambiguous', n('1,250')['code']);
check('12,125 ambiguo (rigoroso)', 'number_ambiguous', n('12,125')['code']);
check('0,125 ok (nessuna migliaia)', '0.125', n('0,125')['value']);
check('1234,567 ok (4 cifre intere)', '1234.567', n('1234,567')['value']);
check('1.250 come intero: intero richiesto', 'integer_required', n('1.250', true)['code']);
check('nbsp attorno ok', '12', n("\xc2\xa012\xc2\xa0", true)['value']);

// --- date
$d1 = CsvValueNormalizer::date('28/02/2025');
$d2 = CsvValueNormalizer::date('2025-02-28');
check('date uguali', $d1['value'], $d2['value']);
check('data ok', true, $d1['ok']);
check('mezzanotte locale', mktime(0, 0, 0, 2, 28, 2025), $d1['value']);
check('31/02/2025 errore', 'date_invalid', CsvValueNormalizer::date('31/02/2025')['code']);
check('2025-02-30 errore', 'date_invalid', CsvValueNormalizer::date('2025-02-30')['code']);
check('anno 2 cifre errore', 'date_invalid', CsvValueNormalizer::date('28/02/25')['code']);
check('29/02/2024 bisestile ok', true, CsvValueNormalizer::date('29/02/2024')['ok']);
check('29/02/2025 errore', 'date_invalid', CsvValueNormalizer::date('29/02/2025')['code']);
check('1/2/2025 ok', mktime(0, 0, 0, 2, 1, 2025), CsvValueNormalizer::date('1/2/2025')['value']);
check('data vuota ok', ['ok' => true, 'value' => null, 'code' => null, 'params' => []], CsvValueNormalizer::date(''));
check('testo errore', 'date_invalid', CsvValueNormalizer::date('ieri')['code']);
check('mm/gg/aaaa americano 13/31 errore', 'date_invalid', CsvValueNormalizer::date('12/31/2025')['code']);
check('anno 0001 errore', 'date_invalid', CsvValueNormalizer::date('01/01/0001')['code']);
check('anno 3000 errore', 'date_invalid', CsvValueNormalizer::date('01/01/3000')['code']);
check('con ora errore', 'date_invalid', CsvValueNormalizer::date('28/02/2025 10:00')['code']);
// ora legale: 30 marzo 2025 (passaggio) e 26 ottobre 2025 restano a mezzanotte locale
check('ora legale marzo', mktime(0, 0, 0, 3, 30, 2025), CsvValueNormalizer::date('30/03/2025')['value']);
check('ora legale ottobre', mktime(0, 0, 0, 10, 26, 2025), CsvValueNormalizer::date('2025-10-26')['value']);
check('data con punto errore', 'date_invalid', CsvValueNormalizer::date('28.02.2025')['code']);

// --- url
check('url ok', 'https://example.org/a?b=1', CsvValueNormalizer::url('https://example.org/a?b=1')['value']);
check('url vuoto ok', '', CsvValueNormalizer::url('')['value']);
check('url senza schema errore', 'url_invalid', CsvValueNormalizer::url('example.org')['code']);
check('url javascript errore', 'url_invalid', CsvValueNormalizer::url('javascript:alert(1)')['code']);
check('url ftp errore', 'url_invalid', CsvValueNormalizer::url('ftp://example.org/x')['code']);
check('url con spazi errore', 'url_invalid', CsvValueNormalizer::url('https://example.org/a b')['code']);
check('url data: errore', 'url_invalid', CsvValueNormalizer::url('data:text/html;base64,AAAA')['code']);

// --- testo
check('testo ok', 'ciao', CsvValueNormalizer::text('  ciao  ', 100)['value']);
check('controllo \\x00 errore', 'text_control_char', CsvValueNormalizer::text("a\x00b", 100)['code']);
check('controllo \\x07 errore', 'text_control_char', CsvValueNormalizer::text("a\x07b", 100)['code']);
check('newline in testo breve errore', 'text_control_char', CsvValueNormalizer::text("a\nb", 100)['code']);
check('newline ammesso se multiline', "a\nb", CsvValueNormalizer::text("a\r\nb", 100, true)['value']);
check('tab ammesso se multiline', "a\tb", CsvValueNormalizer::text("a\tb", 100, true)['value']);
check('lunghezza 300 su 255 errore', 'text_too_long', CsvValueNormalizer::text(str_repeat('x', 300), 255)['code']);
check('lunghezza params', ['massimo' => 255, 'scritti' => 300], CsvValueNormalizer::text(str_repeat('x', 300), 255)['params']);
check('lunghezza esatta ok', true, CsvValueNormalizer::text(str_repeat('x', 255), 255)['ok']);
check('lunghezza in caratteri non byte', true, CsvValueNormalizer::text(str_repeat('à', 255), 255)['ok']);
check('utf8 invalido errore', 'text_encoding', CsvValueNormalizer::text("caff\xe8", 100)['code']);
check('maxLength 0 = illimitato', true, CsvValueNormalizer::text(str_repeat('x', 5000), 0)['ok']);
check('html resta testo (non interpretato)', '<script>alert(1)</script>', CsvValueNormalizer::text('<script>alert(1)</script>', 100)['value']);
check('spazi multipli normalizzati', 'a b', CsvValueNormalizer::text('a    b', 100)['value']);
check('vuoto ok', '', CsvValueNormalizer::text('', 100)['value']);

// --- confronto normalizzato (per ExistingRowMatcher)
check('compareKey case/spazi', CsvValueNormalizer::compareKey("  Società   ALFA "), CsvValueNormalizer::compareKey('società alfa'));
check('compareKey accenti restano distinti', false, CsvValueNormalizer::compareKey('Societa') === CsvValueNormalizer::compareKey('Società'));

// --- sì/no (ezboolean)
function b($raw) { return CsvValueNormalizer::boolean($raw); }
foreach (['sì', 'Sì', 'SÌ', 'si', 'SI', ' sì ', 's', 'S', 'vero', 'true', 'TRUE', 'yes', 'y', '1', 'x', 'X'] as $yes) {
    check("boolean sì: '$yes'", '1', b($yes)['value']);
}
foreach (['no', 'No', 'NO', ' no ', 'n', 'N', 'falso', 'false', 'FALSE', '0'] as $no) {
    check("boolean no: '$no'", '0', b($no)['value']);
}
check('boolean vuoto: non specificato', ['ok' => true, 'value' => '', 'code' => null, 'params' => []], b(''));
check('boolean solo spazi: vuoto', '', b("  \t ")['value']);
foreach (['forse', '2', '-1', 'sì no', '1.0', 'oui', 'ok', 'on'] as $bad) {
    $r = b($bad);
    check("boolean non valido: '$bad'", false, $r['ok']);
    check("boolean codice: '$bad'", 'boolean_invalid', $r['code']);
}
check('boolean non valido: parametro valore', ['valore' => 'forse'], b('forse')['params']);
check('boolean: spazio unificatore (nbsp) attorno', '1', b("\xc2\xa0sì\xc2\xa0")['value']);


// ===== revisione finale: intero oltre int4 (la colonna data_int è a 32 bit), URL con |
check('int4 massimo ok', '2147483647', n('2147483647', true)['value']);
check('int4 minimo ok', '-2147483648', n('-2147483648', true)['value']);
check('oltre int4: errore al controllo', 'number_too_big', n('2147483648', true)['code']);
check('oltre int4 negativo: errore al controllo', 'number_too_big', n('-2147483649', true)['code']);
check('3 miliardi: errore al controllo', 'number_too_big', n('3000000000', true)['code']);
check('decimale grande non è limitato a int4', '3000000000.5', n('3000000000,5', false)['value']);
check('URL con | rifiutato (eZ lo spezza)', 'url_invalid', CsvValueNormalizer::url('https://example.org/a|b')['code']);

done();
