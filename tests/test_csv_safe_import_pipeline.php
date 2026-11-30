<?php
/**
 * Test end-to-end della logica pura: dal file grezzo all'esito del controllo.
 * Run: php extension/occsvimport/tests/test_csv_safe_import_pipeline.php
 */
require __DIR__ . '/csv_test_helper.php';
foreach (['CsvImportMessages', 'CsvValueNormalizer', 'CsvImportReport', 'CsvFileReader', 'ClassImportability', 'ExistingRowMatcher', 'RichTextChecker', 'ReferenceResolver', 'CsvRowValidator', 'ImportGuard', 'SafeImportPipeline'] as $c) {
    require __DIR__ . '/../classes/import/' . $c . '.php';
}

class PResolver implements ReferenceResolver
{
    public function tag($token, $rootTagId, $hideRoot)
    {
        return ['status' => 'none', 'id' => null, 'count' => 0, 'name' => null, 'candidates' => []];
    }

    public function relation($nameOrCode, array $classIdentifiers)
    {
        $map = ['alfa spa' => [10, 'Alfa SpA'], 'beta srl' => [11, 'Beta Srl'], 'gamma' => [12, 'Gamma']];
        $k = CsvValueNormalizer::compareKey($nameOrCode);
        if ($k === 'doppio') {
            return ['status' => 'ambiguous', 'id' => null, 'count' => 2, 'name' => null];
        }
        if (!isset($map[$k])) {
            return ['status' => 'none', 'id' => null, 'count' => 0, 'name' => null];
        }

        return ['status' => 'ok', 'id' => $map[$k][0], 'count' => 1, 'name' => $map[$k][1]];
    }
}

function desc($id, $type, $name, $required = false, array $x = [])
{
    return array_merge(['identifier' => $id, 'type' => $type, 'name' => $name, 'required' => $required, 'options' => [], 'classConstraints' => [],
        'min' => null, 'max' => null, 'maxLength' => 0, 'multiple' => false, 'maxItems' => 0], $x);
}

$descriptors = [
    desc('anno', 'ezinteger', 'Anno', true),
    desc('organizzazione', 'ezobjectrelationlist', 'Organizzazione', true, ['classConstraints' => ['private_organization']]),
    desc('percentuale', 'ezfloat', 'Percentuale', true),
    desc('tipologia', 'ezselection', 'Tipologia', false, ['options' => [['id' => '0', 'name' => 'Diretta'], ['id' => '1', 'name' => 'Indiretta']]]),
    desc('funzioni', 'ezstring', 'Funzioni'),
    desc('matrice', 'ezmatrix', 'Bilanci'),
];
$key = ['anno', 'organizzazione'];
$limits = ['MaxRows' => 500];
$existing = [
    ['id' => 900, 'values' => ['anno' => 2020, 'organizzazione' => [10], 'percentuale' => 10.5, 'tipologia' => [], 'funzioni' => '']],
    ['id' => 901, 'values' => ['anno' => 2021, 'organizzazione' => [10], 'percentuale' => 20.0, 'tipologia' => [], 'funzioni' => '']],
];

function go($csv, $existing = [], $limits = null)
{
    global $descriptors, $key;
    $limits = $limits ?: ['MaxRows' => 500];

    return SafeImportPipeline::run($csv, $descriptors, $key, new PResolver(), $existing, $limits);
}

$H = "Anno;Organizzazione;Percentuale;Tipologia\n";

// ===== file valido
$r = go($H . "2025;Alfa SpA;12,5;Diretta\n2025;Beta Srl;3;Indiretta\n");
check('valido: nessun errore fatale', null, $r['fatal']);
check('valido: nessun errore', false, $r['report']->hasErrors());
check('valido: conteggi', ['new' => 2, 'identical' => 0, 'errors' => 0, 'rows' => 2, 'warnings' => 0], $r['counts']);
check('valido: righe da creare', [2, 3], array_column($r['rows'], 'row'));
check('valido: valori', ['anno' => '2025', 'organizzazione' => [10], 'percentuale' => '12.5', 'tipologia' => ['0']], $r['rows'][0]['values']);
check('anteprima: intestazioni', ['Anno', 'Organizzazione', 'Percentuale', 'Tipologia'], $r['preview']['headers']);
check('anteprima: nome dell\'ufficio agganciato', ['2025', 'Alfa SpA', '12,5', 'Diretta'], $r['preview']['rows'][0]['cells']);

// BOM e CRLF
$r = go("\xEF\xBB\xBF" . str_replace("\n", "\r\n", $H . "2025;Alfa SpA;1;\n"));
check('BOM + CRLF ok', 0, $r['report']->errorCount());
check('BOM + CRLF: 1 nuova', 1, $r['counts']['new']);
check('testo senza BOM per l\'hash', "Anno;", substr($r['text'], 0, 5));

// ===== errori di file
$r = go("Anno;Societ\xe0\n1;2\n");
check('Windows-1252: fatale', 'encoding_not_utf8', $r['fatal']['code']);
check('Windows-1252: nessuna riga analizzata', 0, $r['counts']['rows']);
$r = go("Anno,Organizzazione,Percentuale\n2025,Alfa SpA,1\n");
check('virgola: fatale', 'delimiter_wrong', $r['fatal']['code']);
check('vuoto: fatale', 'file_empty', go('')['fatal']['code']);
check('solo intestazione: fatale', 'file_empty', go($H)['fatal']['code']);
check('solo righe vuote dopo l\'intestazione: fatale', 'file_empty', go($H . ";;;\n  ;;;\n")['fatal']['code']);
check('virgolette non chiuse', 'csv_malformed', go($H . "\"2025;Alfa SpA;1;\n")['fatal']['code']);

$big = $H;
for ($i = 0; $i < 501; $i++) { $big .= (1000 + $i) . ";Alfa SpA;1;\n"; }
$r = go($big);
check('501 righe: fatale', 'too_many_rows', $r['fatal']['code']);
check('501: params', ['righe' => 501, 'massimo' => 500], $r['fatal']['params']);
$ok500 = $H;
for ($i = 0; $i < 500; $i++) { $ok500 .= (1000 + $i) . ";Alfa SpA;1;\n"; }
$r = go($ok500);
check('500 righe: ok', null, $r['fatal']);
check('500 righe: 500 nuove', 500, $r['counts']['new']);

// colonna obbligatoria mancante / remoteId / sconosciuta
$r = go("Anno;Organizzazione\n2025;Alfa SpA\n");
check('manca colonna obbligatoria: errore di file', true, $r['report']->hasErrors());
check('manca colonna: righe non analizzate', 0, $r['counts']['rows']);
check('manca colonna: messaggio', true, strpos($r['report']->rows()[0]['message'], 'Manca la colonna Percentuale') !== false);
$r = go("Anno;Organizzazione;Percentuale;remoteId\n2025;Alfa SpA;1;abc\n");
check('remoteId: errore', true, $r['report']->hasErrors());
check('remoteId: codice', 'column_not_allowed', $r['report']->rows()[0]['code']);
$r = go("Anno;Organizzazione;Percentuale;Note interne\n2025;Alfa SpA;1;x\n");
check('colonna sconosciuta: solo avviso', false, $r['report']->hasErrors());
check('colonna sconosciuta: 1 avviso', 1, $r['counts']['warnings']);
check('colonna sconosciuta: la riga si importa', 1, $r['counts']['new']);
$r = go("Anno;Organizzazione;Percentuale;Bilanci\n2025;Alfa SpA;1;dati\n");
check('colonna di tipo non supportato: ignorata (avviso)', 1, $r['counts']['warnings']);

// ===== righe con errori: tutto o niente, tutte segnalate
$csv = $H . "2025;Alfa SpA;12a;\n2026;Nessuna;5;Diretta\n2027;Alfa SpA;;\n2028;Alfa SpA;1;Controllata\n2029;Beta Srl;1;\n";
$r = go($csv);
check('errori: nessun fatale', null, $r['fatal']);
check('errori: righe con errore', [2, 3, 4, 5], $r['report']->errorRows());
check('errori: conteggi', 4, $r['counts']['errors']);
check('errori: nessuna anteprima', [], $r['preview']['rows']);
$ann = $r['report']->toAnnotatedCsv($r['headers'], $r['originalRows']);
$lines = preg_split('/\r?\n/', trim(substr($ann, 3)));
check('file con esito: intestazione', 'Anno;Organizzazione;Percentuale;Tipologia;Esito', $lines[0]);
check('file con esito: riga corretta marcata OK', true, substr($lines[5], -3) === ';OK');
check('file con esito: righe errate con messaggio', true, strpos($lines[1], 'non è un numero') !== false);

// righe vuote nel mezzo: ignorate, numerazione Excel stabile
$r = go($H . "2025;Alfa SpA;1;\n\n;;;\n2026;Alfa SpA;1;\n");
check('righe vuote ignorate', 2, $r['counts']['rows']);
check('numerazione con righe vuote', [2, 5], array_column($r['rows'], 'row'));

// ===== confronto con l'esistente (D8)
$r = go($H . "2020;alfa  spa;10,5;\n2022;Alfa SpA;1;\n", $existing);
check('identica saltata, nuova creata', ['new' => 1, 'identical' => 1, 'errors' => 0, 'rows' => 2, 'warnings' => 0], $r['counts']);
check('solo la nuova da creare', [3], array_column($r['rows'], 'row'));
$r = go($H . "2021;Alfa SpA;99;\n", $existing);
check('stessa chiave, valore diverso: errore', 'already_exists_different', $r['report']->rows()[0]['code']);
check('conflitto: riga segnalata', [2], $r['report']->errorRows());
check('conflitto: non si importa nulla (nessuna anteprima)', [], $r['preview']['rows']);
// ricaricare lo stesso file dopo un import completo: tutto identico, niente errore e niente da fare
$r = go($H . "2020;Alfa SpA;10,5;\n2021;Alfa SpA;20;\n", $existing);
check('doppio caricamento: tutte identiche', ['new' => 0, 'identical' => 2], ['new' => $r['counts']['new'], 'identical' => $r['counts']['identical']]);
check('doppio caricamento: nessun errore', false, $r['report']->hasErrors());
check('doppio caricamento: nessun errore fatale', null, $r['fatal']);
// interruzione a metà: il file completo crea solo le mancanti
$r = go($H . "2020;Alfa SpA;10,5;\n2021;Alfa SpA;20;\n2022;Alfa SpA;1;\n2023;Alfa SpA;2;\n", $existing);
check('ripresa dopo interruzione: 2 identiche, 2 nuove', [2, 2], [$r['counts']['identical'], $r['counts']['new']]);

// duplicati nel file
$r = go($H . "2025;Alfa SpA;1;\n2025;ALFA SpA;2;\n");
check('duplicato nel file', [3], $r['report']->errorRows());
check('duplicato: codice', 'duplicate_row', $r['report']->rows()[0]['code']);

// più errori sulla stessa riga + ufficio ambiguo
$r = go($H . "x;doppio;y;\n");
check('3 errori nella riga', 3, $r['report']->errorCount());
check('ambiguo segnalato', true, in_array('relation_ambiguous', array_column($r['report']->rows(), 'code'), true));

// valori ostili: HTML, formule, lungo
$r = go($H . "2025;Alfa SpA;1;\n");
$d2 = $descriptors;
$d2[] = desc('note', 'ezstring', 'Note');
$r = SafeImportPipeline::run("Anno;Organizzazione;Percentuale;Note\n2025;Alfa SpA;1;<script>alert(1)</script>\n2026;Alfa SpA;1;=HYPERLINK(\"http://x\")\n", $d2, $key, new PResolver(), [], ['MaxRows' => 500]);
check('HTML e formule restano testo', ['<script>alert(1)</script>', '=HYPERLINK("http://x")'], [$r['rows'][0]['values']['note'], $r['rows'][1]['values']['note']]);
$r = SafeImportPipeline::run("Anno;Organizzazione;Percentuale;Note\n2025;Alfa SpA;1;" . str_repeat('x', 5000) . "\n", $d2, $key, new PResolver(), [], ['MaxRows' => 500]);
check('stringa di 5000 caratteri: errore', 'text_too_long', $r['report']->rows()[0]['code']);
$r = SafeImportPipeline::run("Anno;Organizzazione;Percentuale;Note\n2025;Alfa SpA;1;a\x07b\n", $d2, $key, new PResolver(), [], ['MaxRows' => 500]);
check('carattere di controllo: errore', 'text_control_char', $r['report']->rows()[0]['code']);

// anteprima: massimo 5 righe
$six = $H;
for ($i = 0; $i < 8; $i++) { $six .= (2001 + $i) . ";Alfa SpA;1;\n"; }
$r = go($six);
check('anteprima massimo 5', 5, count($r['preview']['rows']));
check('anteprima: numeri di riga', [2, 3, 4, 5, 6], array_column($r['preview']['rows'], 'row'));

// l'hash dipende solo dal contenuto decodificato (BOM non conta)
check('hash stabile col BOM', hash('sha256', go($H . "2025;Alfa SpA;1;\n")['text']), hash('sha256', go("\xEF\xBB\xBF" . $H . "2025;Alfa SpA;1;\n")['text']));

// ===== precaricamento: solo i figli con la stessa chiave di una riga del file
$children = [];
foreach (range(1, 500) as $n) {
    $children[] = ['id' => 1000 + $n, 'values' => ['anno' => 1990 + $n % 100, 'organizzazione' => [10 + ($n % 3)]], 'load' => function () use ($n) {
        return ['anno' => 1990 + $n % 100, 'organizzazione' => [10 + ($n % 3)], 'percentuale' => '12.5'];
    }];
}
$asked = [];
$spy = function (array $ids, array $columns) use (&$asked) { $asked[] = [$ids, $columns]; };
// anno 1991 + org 11 (n=1? n%100=1, n%3=1 -> n=1 e n=301...) : cerco la chiave di n=1
$r = SafeImportPipeline::run($H . "1991;Beta Srl;12,5;\n2090;Alfa SpA;3;\n", $descriptors, $key, new PResolver(), $children, $limits, $spy);
check('precarica una volta sola', 1, count($asked));
check('precarica solo i figli con la stessa chiave (n=1 e n=301 la condividono)', [1001, 1301], $asked[0][0]);
check('precarica solo le colonne con almeno un valore (tipologia è vuota)', ['anno', 'organizzazione', 'percentuale'], $asked[0][1]);
check('esito: una identica e una nuova', [1, 1], [$r['counts']['identical'], $r['counts']['new']]);
$asked = [];
SafeImportPipeline::run($H . "2090;Alfa SpA;3;\n", $descriptors, $key, new PResolver(), $children, $limits, $spy);
check('nessun candidato: nessun precaricamento', [], $asked);
$asked = [];
SafeImportPipeline::run($H . "1991;Nessuno;12,5;\n", $descriptors, $key, new PResolver(), $children, $limits, $spy);
check('riga con errore: nessun precaricamento', [], $asked);

done();
