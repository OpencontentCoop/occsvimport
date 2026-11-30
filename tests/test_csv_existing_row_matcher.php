<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_existing_row_matcher.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvValueNormalizer.php';
require __DIR__ . '/../classes/import/RichTextChecker.php';
require __DIR__ . '/../classes/import/ExistingRowMatcher.php';

$types = [
    'anno' => 'ezinteger',
    'organizzazione' => 'ezobjectrelationlist',
    'percentuale' => 'ezfloat',
    'tipologia' => 'ezselection',
    'note' => 'ezstring',
    'inizio' => 'ezdate',
];
$key = ['anno', 'organizzazione'];

$existing = [
    ['id' => 100, 'values' => ['anno' => 2024, 'organizzazione' => [10], 'percentuale' => 12.5, 'tipologia' => ['1'], 'note' => 'Nota  Uno', 'inizio' => mktime(0, 0, 0, 1, 1, 2024)]],
    ['id' => 101, 'values' => ['anno' => 2025, 'organizzazione' => [10], 'percentuale' => 5.0, 'tipologia' => [], 'note' => '', 'inizio' => null]],
    ['id' => 102, 'trashed' => true, 'values' => ['anno' => 2026, 'organizzazione' => [10], 'percentuale' => 1.0]],
];

function cl($row, $existing, $key, $types) { return ExistingRowMatcher::classify($row, $existing, $key, $types); }

// nuova: chiave assente
$r = cl(['anno' => '2023', 'organizzazione' => [10], 'percentuale' => '1'], $existing, $key, $types);
check('chiave assente = new', ['status' => 'new', 'existingId' => null], $r);

// identica (valori normalizzati: numeri come numeri, testo senza maiuscole/spazi)
$r = cl(['anno' => '2024', 'organizzazione' => [10], 'percentuale' => '12.50', 'tipologia' => ['1'], 'note' => 'nota uno', 'inizio' => mktime(0, 0, 0, 1, 1, 2024)], $existing, $key, $types);
check('identica', ['status' => 'identical', 'existingId' => 100], $r);

// conflitto: un valore diverso
$r = cl(['anno' => '2024', 'organizzazione' => [10], 'percentuale' => '13'], $existing, $key, $types);
check('un valore diverso = conflict', ['status' => 'conflict', 'existingId' => 100], $r);

// colonne assenti nel file non si confrontano
$r = cl(['anno' => '2024', 'organizzazione' => [10]], $existing, $key, $types);
check('solo chiave: identica sulle colonne presenti', 'identical', $r['status']);

// cella vuota = non specificata: non si scrive e non si confronta (eZ mette il suo predefinito, es. 0 per un intero)
$r = cl(['anno' => '2024', 'organizzazione' => [10], 'note' => ''], $existing, $key, $types);
check('vuoto nel file: non è un conflitto', 'identical', $r['status']);
$e0 = [['id' => 800, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'onere' => 0, 'inizio' => null]]];
$t0 = ['anno' => 'ezinteger', 'organizzazione' => 'ezobjectrelationlist', 'onere' => 'ezinteger', 'inizio' => 'ezdate'];
check('intero vuoto nel file vs 0 di eZ: identica (secondo caricamento dopo un import riuscito)', 'identical', cl(['anno' => '2024', 'organizzazione' => [1], 'onere' => '', 'inizio' => null], $e0, $key, $t0)['status']);
check('valore presente nel file e diverso: conflitto', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'onere' => '5'], $e0, $key, $t0)['status']);

// vuoto vs vuoto = identica
$r = cl(['anno' => '2025', 'organizzazione' => [10], 'note' => '', 'inizio' => null, 'tipologia' => []], $existing, $key, $types);
check('vuoto vs vuoto identica', 'identical', $r['status']);

// figlio nel cestino non conta
$r = cl(['anno' => '2026', 'organizzazione' => [10], 'percentuale' => '1'], $existing, $key, $types);
check('cestino non conta', 'new', $r['status']);

// stessa organizzazione ma altra: chiave diversa
$r = cl(['anno' => '2024', 'organizzazione' => [11], 'percentuale' => '12.5'], $existing, $key, $types);
check('altra organizzazione = new', 'new', $r['status']);

// relazioni: ordine ininfluente
$e2 = [['id' => 200, 'values' => ['anno' => 2024, 'organizzazione' => [3, 1]]]];
check('ordine relazioni ininfluente', 'identical', cl(['anno' => '2024', 'organizzazione' => [1, 3]], $e2, $key, $types)['status']);

// date: stesso giorno anche con timestamp diverso (fuso/ora legale)
$e3 = [['id' => 300, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'inizio' => mktime(0, 0, 0, 3, 30, 2025) + 3600]]];
check('stesso giorno = identica', 'identical', cl(['anno' => '2024', 'organizzazione' => [1], 'inizio' => mktime(0, 0, 0, 3, 30, 2025)], $e3, $key, $types)['status']);
check('giorno diverso = conflict', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'inizio' => mktime(0, 0, 0, 3, 31, 2025)], $e3, $key, $types)['status']);

// più figli con la stessa chiave (già duplicati): se uno è identico, identica
$e4 = [
    ['id' => 400, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'note' => 'a']],
    ['id' => 401, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'note' => 'b']],
];
check('duplicati esistenti, uno identico', ['status' => 'identical', 'existingId' => 401], cl(['anno' => '2024', 'organizzazione' => [1], 'note' => 'b'], $e4, $key, $types));
check('duplicati esistenti, nessuno identico', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'note' => 'c'], $e4, $key, $types)['status']);

// keyOf coerente (usato anche per i duplicati dentro il file)
check('keyOf stessa chiave', ExistingRowMatcher::keyOf(['anno' => '2024', 'organizzazione' => [10]], $key, $types), ExistingRowMatcher::keyOf(['anno' => 2024, 'organizzazione' => [10]], $key, $types));
check('keyOf diversa', false, ExistingRowMatcher::keyOf(['anno' => '2024', 'organizzazione' => [10]], $key, $types) === ExistingRowMatcher::keyOf(['anno' => '2025', 'organizzazione' => [10]], $key, $types));
check('keyOf testo senza maiuscole/spazi', ExistingRowMatcher::keyOf(['note' => ' A  b '], ['note'], $types), ExistingRowMatcher::keyOf(['note' => 'a b'], ['note'], $types));
// separatore non confondibile: ("1","23") != ("12","3")
$t2 = ['a' => 'ezstring', 'b' => 'ezstring'];
check('keyOf senza collisioni', false, ExistingRowMatcher::keyOf(['a' => '1', 'b' => '23'], ['a', 'b'], $t2) === ExistingRowMatcher::keyOf(['a' => '12', 'b' => '3'], ['a', 'b'], $t2));
// selezione: l'id 0 (prima opzione) è un valore, non un vuoto
$e5 = [['id' => 500, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'tipologia' => []]]];
check('selezione id 0 vs vuoto = conflict', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'tipologia' => ['0']], $e5, $key, $types)['status']);
check('selezione id 0 vs id 0 = identica', 'identical', cl(['anno' => '2024', 'organizzazione' => [1], 'tipologia' => ['0']], [['id' => 501, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'tipologia' => ['0']]]], $key, $types)['status']);
// tag: ordine ininfluente, id diversi = diverso
$tt = ['anno' => 'ezinteger', 'organizzazione' => 'ezobjectrelationlist', 'licenza' => 'eztags'];
$et = [['id' => 700, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'licenza' => [5, 3]]]];
check('tag: ordine ininfluente', 'identical', cl(['anno' => '2024', 'organizzazione' => [1], 'licenza' => [3, 5]], $et, $key, $tt)['status']);
check('tag: insieme diverso = conflitto', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'licenza' => [3]], $et, $key, $tt)['status']);
// testo formattato: si confronta il testo, non il markup
$tx = ['anno' => 'ezinteger', 'organizzazione' => 'ezobjectrelationlist', 'descrizione' => 'ezxmltext'];
$ex = [['id' => 900, 'values' => ['anno' => 2024, 'organizzazione' => [1], 'descrizione' => ['plain' => 'Testo  con grassetto']]]];
check('testo formattato: stesso testo con markup diverso = identica', 'identical', cl(['anno' => '2024', 'organizzazione' => [1], 'descrizione' => ['html' => '<p>testo con <b>grassetto</b></p>', 'plain' => 'testo con grassetto']], $ex, $key, $tx)['status']);
check('testo formattato: testo diverso = conflitto', 'conflict', cl(['anno' => '2024', 'organizzazione' => [1], 'descrizione' => ['html' => '<p>altro</p>', 'plain' => 'altro']], $ex, $key, $tx)['status']);
// figli con valori pigri: l'indice usa solo la chiave, i valori completi si caricano solo per la stessa chiave
$loaded = [];
$lazy = [];
foreach (range(1, 1000) as $n) {
    $lazy[] = ['id' => $n, 'values' => ['anno' => 2000 + $n % 100, 'organizzazione' => [$n]], 'load' => function () use ($n, &$loaded) {
        $loaded[] = $n;

        return ['anno' => 2000 + $n % 100, 'organizzazione' => [$n], 'percentuale' => 7.5];
    }];
}
$res = cl(['anno' => '2005', 'organizzazione' => [5], 'percentuale' => '7.5'], $lazy, $key, $types);
check('pigro: identica', 'identical', $res['status']);
check('pigro: caricato solo il figlio con la stessa chiave', [5], $loaded);
$loaded = [];
$res = cl(['anno' => '2005', 'organizzazione' => [5], 'percentuale' => '9'], $lazy, $key, $types);
check('pigro: conflitto', 'conflict', $res['status']);
$loaded = [];
$res = cl(['anno' => '2099', 'organizzazione' => [99999], 'percentuale' => '1'], $lazy, $key, $types);
check('pigro: nuova, nessun figlio caricato', [[], 'new'], [$loaded, $res['status']]);
// elenco figli vuoto
check('nessun figlio = new', 'new', cl(['anno' => '2024', 'organizzazione' => [1]], [], $key, $types)['status']);

// sì/no: forma canonica (esistente 1/0 numerico o stringa, riga '1'/'0')
check('boolean canonical: 1', '1', ExistingRowMatcher::canonical('ezboolean', 1));
check('boolean canonical: "1"', '1', ExistingRowMatcher::canonical('ezboolean', '1'));
check('boolean canonical: 0', '0', ExistingRowMatcher::canonical('ezboolean', 0));
check('boolean canonical: "0"', '0', ExistingRowMatcher::canonical('ezboolean', '0'));
check('boolean canonical: vuoto', '', ExistingRowMatcher::canonical('ezboolean', ''));
check('boolean canonical: null', '', ExistingRowMatcher::canonical('ezboolean', null));
$bt = ['k' => 'ezstring', 'f' => 'ezboolean'];
$m = ExistingRowMatcher::classify(['k' => 'a', 'f' => '1'], [['id' => 1, 'values' => ['k' => 'a', 'f' => 1]]], ['k'], $bt);
check('boolean: stesso valore = identico', 'identical', $m['status']);
$m = ExistingRowMatcher::classify(['k' => 'a', 'f' => '0'], [['id' => 1, 'values' => ['k' => 'a', 'f' => 1]]], ['k'], $bt);
check('boolean: valore diverso = conflitto', 'conflict', $m['status']);
$m = ExistingRowMatcher::classify(['k' => 'a', 'f' => ''], [['id' => 1, 'values' => ['k' => 'a', 'f' => 1]]], ['k'], $bt);
check('boolean: vuoto nella riga = non confrontato', 'identical', $m['status']);


// ===== revisione finale: date prima del 1970 (timestamp negativi) non sono "vuote"
check('timestamp negativo resta', -141000000, ExistingRowMatcher::timestampFromDb(-141000000));
check('timestamp negativo da stringa', -3600, ExistingRowMatcher::timestampFromDb('-3600'));
check('zero = vuoto', null, ExistingRowMatcher::timestampFromDb(0));
check('null = vuoto', null, ExistingRowMatcher::timestampFromDb(null));
check('stringa vuota = vuoto', null, ExistingRowMatcher::timestampFromDb(''));
check('timestamp normale', 1700000000, ExistingRowMatcher::timestampFromDb('1700000000'));

done();
