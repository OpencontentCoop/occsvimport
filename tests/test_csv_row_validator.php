<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_row_validator.php
 */
require __DIR__ . '/csv_test_helper.php';
foreach (['CsvImportMessages', 'CsvValueNormalizer', 'CsvImportReport', 'CsvFileReader', 'ClassImportability', 'ExistingRowMatcher', 'RichTextChecker', 'ReferenceResolver', 'CsvRowValidator'] as $c) {
    require __DIR__ . '/../classes/import/' . $c . '.php';
}

/** Resolver finto: nome normalizzato => elenco di contenuti. */
class FakeResolver implements ReferenceResolver
{
    public $calls = 0;

    public $data = [
        'alfa s.p.a.' => [['id' => 10, 'name' => 'Alfa S.p.A.']],
        'società beta' => [['id' => 20, 'name' => 'Società Beta'], ['id' => 21, 'name' => 'Società Beta']],
        'rossi, bianchi & c.' => [['id' => 40, 'name' => 'Rossi, Bianchi & C.']],
        'rossi' => [['id' => 41, 'name' => 'Rossi']],
        'bianchi & c.' => [['id' => 42, 'name' => 'Bianchi & C.']],
        'cod-001' => [['id' => 30, 'name' => 'Gamma (per codice)']],
        'mario' => [['id' => 50, 'name' => 'Mario']],
        'luigi' => [['id' => 51, 'name' => 'Luigi']],
    ];

    /** albero finto: radice 5 (nascosta) / 'cc0'=51, 'aperta'=52 (Licenze), 'dati/aperta'=53; "Aperta" è ambiguo */
    public function tag($token, $rootTagId, $hideRoot)
    {
        $k = CsvValueNormalizer::compareKey($token);
        $map = ['cc0' => [51, 'CC0'], 'cc-by' => [54, 'CC-BY'], 'dati/aperta' => [53, 'Dati/Aperta'], 'rossi/bianchi' => [55, 'Rossi/Bianchi']];
        if ($k === 'aperta') {
            return ['status' => 'ambiguous', 'id' => null, 'count' => 2, 'name' => null, 'candidates' => ['Aperta', 'Dati/Aperta']];
        }
        if (!isset($map[$k])) {
            return ['status' => 'none', 'id' => null, 'count' => 0, 'name' => null, 'candidates' => []];
        }

        return ['status' => 'ok', 'id' => $map[$k][0], 'count' => 1, 'name' => $map[$k][1], 'candidates' => [$map[$k][1]]];
    }

    public function relation($nameOrCode, array $classIdentifiers)
    {
        $this->calls++;
        $k = CsvValueNormalizer::compareKey($nameOrCode);
        $found = isset($this->data[$k]) ? $this->data[$k] : [];
        if (count($found) === 0) {
            return ['status' => 'none', 'id' => null, 'count' => 0, 'name' => null];
        }
        if (count($found) > 1) {
            return ['status' => 'ambiguous', 'id' => null, 'count' => count($found), 'name' => null];
        }

        return ['status' => 'ok', 'id' => $found[0]['id'], 'count' => 1, 'name' => $found[0]['name']];
    }
}

function d($id, $type, $name, $required = false, array $extra = [])
{
    return array_merge(['identifier' => $id, 'type' => $type, 'name' => $name, 'required' => $required, 'options' => [], 'classConstraints' => [],
        'min' => null, 'max' => null, 'maxLength' => 0, 'multiple' => false, 'maxItems' => 0], $extra);
}

function attributes()
{
    return [
        d('anno', 'ezinteger', 'Anno', true, ['min' => 1990, 'max' => 2100]),
        d('organizzazione', 'ezobjectrelationlist', 'Organizzazione', true, ['classConstraints' => ['private_organization'], 'maxItems' => 1]),
        d('percentuale_partecipazione', 'ezfloat', 'Percentuale di partecipazione', true, ['min' => 0, 'max' => 100]),
        d('tipologia', 'ezselection', 'Tipologia', false, ['options' => [['id' => '0', 'name' => 'Diretta'], ['id' => '1', 'name' => 'Indiretta']]]),
        d('funzioni_attribuite', 'ezstring', 'Funzioni attribuite', false, ['maxLength' => 255]),
        d('note', 'eztext', 'Note'),
        d('inizio', 'ezdate', 'Data inizio'),
        d('sito', 'ezurl', 'Sito'),
        d('rappresentanti', 'ezobjectrelationlist', 'Rappresentanti', false, ['classConstraints' => ['user']]),
        d('bilanci', 'ezmatrix', 'Bilanci recenti'),
        d('descrizione', 'ezxmltext', 'Descrizione'),
        d('licenza', 'eztags', 'Licenza', false, ['maxItems' => 2, 'rootTagId' => 5, 'hideRoot' => true]),
    ];
}

/** anno progressivo: righe diverse hanno chiavi diverse (altrimenti scatta il controllo dei duplicati) */
function y() { static $n = 2000; return (string)(++$n); }

function newValidator($resolver = null, array $key = ['anno', 'organizzazione'])
{
    $v = new CsvRowValidator(attributes(), $resolver ?: new FakeResolver());
    $v->setKeyColumns($key);

    return $v;
}

function headersOk(CsvRowValidator $v, array $headers)
{
    $rep = new CsvImportReport();
    $ok = $v->setHeaders($headers, $rep);

    return [$ok, $rep];
}

function row(CsvRowValidator $v, $n, array $cells, CsvImportReport $rep)
{
    return $v->validate($n, $cells, $rep);
}

$H = ['Anno', 'Organizzazione', 'Percentuale di partecipazione'];

// ===== intestazioni
list($ok, $rep) = headersOk(newValidator(), $H);
check('intestazioni ok', true, $ok);
check('nessun errore', false, $rep->hasErrors());

list($ok, $rep) = headersOk(newValidator(), [' ANNO ', 'organizzazione', 'percentuale_partecipazione']);
check('per identificatore, nome, maiuscole e spazi', true, $ok);

list($ok, $rep) = headersOk(newValidator(), ['Anno *', 'Organizzazione *', 'Percentuale di partecipazione *']);
check('asterisco del modello ignorato', true, $ok);

list($ok, $rep) = headersOk(newValidator(), ['Anno', 'Organizzazione']);
check('manca colonna obbligatoria: non ok', false, $ok);
check('errore di file', [0], array_column($rep->rows(), 'row'));
check('messaggio con nome italiano', 'Manca la colonna Percentuale di partecipazione. Usa il modello per avere le intestazioni giuste.', $rep->rows()[0]['message']);

list($ok, $rep) = headersOk(newValidator(), array_merge($H, ['Note interne']));
check('colonna sconosciuta: avviso, non errore', true, $ok);
check('avviso', 1, $rep->warningCount());
check('avviso nominato', 'La colonna Note interne non è prevista e verrà ignorata.', $rep->rows()[0]['message']);

list($ok, $rep) = headersOk(newValidator(), array_merge($H, ['Bilanci recenti']));
check('colonna di tipo non supportato: ignorata con avviso', true, $ok);
check('avviso per tipo non supportato', 1, $rep->warningCount());

list($ok, $rep) = headersOk(newValidator(), array_merge($H, ['remoteId']));
check('colonna remoteId: errore', false, $ok);
check('codice column_not_allowed', 'column_not_allowed', $rep->rows()[0]['code']);
list($ok, $rep) = headersOk(newValidator(), array_merge($H, [' REMOTEID ']));
check('remoteId con spazi/maiuscole: errore', false, $ok);
list($ok, $rep) = headersOk(newValidator(), array_merge($H, ['remote_id']));
check('remote_id: errore', false, $ok);

list($ok, $rep) = headersOk(newValidator(), array_merge($H, ['anno']));
check('colonna duplicata: errore', false, $ok);
check('codice column_duplicate', 'column_duplicate', $rep->rows()[0]['code']);

$amb = new CsvRowValidator([d('a', 'ezstring', 'Dato'), d('b', 'ezstring', 'dato')], new FakeResolver());
$rep = new CsvImportReport();
check('intestazione ambigua: errore', false, $amb->setHeaders(['Dato'], $rep));
check('codice column_ambiguous', 'column_ambiguous', $rep->rows()[0]['code']);
$msg = $rep->rows()[0]['message'];
check('ambigua: il messaggio elenca le intestazioni possibili (a)', true, strpos($msg, 'Dato [a]') !== false);
check('ambigua: il messaggio elenca le intestazioni possibili (b)', true, strpos($msg, 'dato [b]') !== false);
check('ambigua: il messaggio dice come fare', true, strpos($msg, 'parentesi quadre') !== false);
// le due forme che disambiguano: "Nome [identificatore]" (come nel modello) e l'identificatore da solo
$amb2 = new CsvRowValidator([d('a', 'ezstring', 'Dato'), d('b', 'ezstring', 'dato')], new FakeResolver());
$rep2 = new CsvImportReport();
check('"Nome [id]" risolve l\'ambiguità', true, $amb2->setHeaders(['Dato [a]'], $rep2));
check('"Nome [id]": colonna associata ad a', ['a'], $amb2->mappedIdentifiers());
$amb3 = new CsvRowValidator([d('a', 'ezstring', 'Dato'), d('b', 'ezstring', 'dato')], new FakeResolver());
$rep3 = new CsvImportReport();
check('due campi omonimi, entrambi con "Nome [id]": ok', true, $amb3->setHeaders(['Dato [a]', 'Dato [b]'], $rep3));
check('due campi omonimi: mappati su campi diversi', ['a', 'b'], $amb3->mappedIdentifiers());
$amb4 = new CsvRowValidator([d('a', 'ezstring', 'Dato'), d('b', 'ezstring', 'dato')], new FakeResolver());
$rep4 = new CsvImportReport();
check('identificatore da solo risolve l\'ambiguità', true, $amb4->setHeaders(['b'], $rep4));
check('identificatore da solo: colonna associata a b', ['b'], $amb4->mappedIdentifiers());
$amb5 = new CsvRowValidator([d('a', 'ezstring', 'Dato'), d('b', 'ezstring', 'dato')], new FakeResolver());
$rep5 = new CsvImportReport();
check('stesso campo due volte (anche con forme diverse): errore', false, $amb5->setHeaders(['Dato [a]', 'a'], $rep5));
check('stesso campo due volte: column_duplicate', 'column_duplicate', $rep5->rows()[0]['code']);

list($ok, $rep) = headersOk(newValidator(), ['', 'Anno', 'Organizzazione', 'Percentuale di partecipazione']);
check('intestazione vuota: avviso, ignorata', true, $ok);

// la colonna della chiave deve esserci
$kv = new CsvRowValidator([d('anno', 'ezinteger', 'Anno'), d('organizzazione', 'ezobjectrelationlist', 'Organizzazione', false, ['classConstraints' => ['x']])], new FakeResolver());
$kv->setKeyColumns(['anno', 'organizzazione']);
$rep = new CsvImportReport();
check('chiave assente dall\'intestazione: errore', false, $kv->setHeaders(['Anno'], $rep));
check('chiave assente: codice', 'column_missing', $rep->rows()[0]['code']);

// ===== righe valide
$v = newValidator();
$rep = new CsvImportReport();
$v->setHeaders($H, $rep);
$res = row($v, 2, ['2025', 'Alfa S.p.A.', '12,5'], $rep);
check('riga valida: stato ok', 'ok', $res['status']);
check('valori normalizzati', ['anno' => '2025', 'organizzazione' => [10], 'percentuale_partecipazione' => '12.5'], $res['values']);
check('anteprima con il nome del contenuto agganciato', 'Alfa S.p.A.', $res['display']['organizzazione']);
check('anteprima percentuale', '12,5', $res['display']['percentuale_partecipazione']);
check('nessun errore', false, $rep->hasErrors());

// nome con maiuscole/spazi diversi
$res = row($v, 3, ['2024', '  alfa   S.P.A. ', '1'], $rep);
check('nome con maiuscole e spazi diversi riconosciuto', [10], $res['values']['organizzazione']);

// per codice
$res = row($v, 4, ['2023', 'COD-001', '1'], $rep);
check('relazione per codice', [30], $res['values']['organizzazione']);

// ===== errori di riga
$v = newValidator();
$rep = new CsvImportReport();
$v->setHeaders($H, $rep);
$res = row($v, 4, ['2025', 'Alfa S.p.A.', ''], $rep);
check('obbligatorio vuoto: errore', 'error', $res['status']);
check('values vuoto su errore', [], $res['values']);
check('messaggio riga/colonna', 'Riga 4 · Percentuale di partecipazione: è obbligatoria.', $rep->rows()[0]['message']);

$rep = new CsvImportReport();
$res = row($v, 5, ['', '', ''], $rep);
check('tutti i campi vuoti = riga ignorata', 'blank', $res['status']);
check('riga ignorata senza messaggi', 0, count($rep->rows()));

$rep = new CsvImportReport();
$res = row($v, 6, ["  ", ' ', "\xc2\xa0"], $rep);
check('solo spazi = riga ignorata', 'blank', $res['status']);

$rep = new CsvImportReport();
row($v, 7, ['2025', 'Alfa S.p.A.', '12a'], $rep);
check('numero non valido', 'number_invalid', $rep->rows()[0]['code']);

$rep = new CsvImportReport();
row($v, 7, ['x', 'Alfa S.p.A.', '5'], $rep);
check('anno non numerico: messaggio da intero', 'integer_required', $rep->rows()[0]['code']);

$rep = new CsvImportReport();
row($v, 8, ['2025,5', 'Alfa S.p.A.', '5'], $rep);
check('anno decimale', 'integer_required', $rep->rows()[0]['code']);

$rep = new CsvImportReport();
row($v, 9, ['1850', 'Alfa S.p.A.', '5'], $rep);
check('sotto il minimo', 'number_too_small', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
row($v, 9, ['2200', 'Alfa S.p.A.', '5'], $rep);
check('sopra il massimo', 'number_too_large', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
row($v, 9, ['2025', 'Alfa S.p.A.', '100,5'], $rep);
check('percentuale oltre 100', 'number_too_large', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = row($v, 9, ['2025', 'Alfa S.p.A.', '0'], $rep);
check('zero è un valore valido (non "vuoto")', 'ok', $res['status']);
check('zero normalizzato', '0', $res['values']['percentuale_partecipazione']);

$rep = new CsvImportReport();
row($v, 10, ['2025', 'Societa Alfa', '5'], $rep);
check('ufficio non trovato', 'relation_none', $rep->rows()[0]['code']);
check('messaggio ufficio non trovato', 'Riga 10 · Organizzazione: non trovo «Societa Alfa» tra i contenuti del sito. Controlla l\'elenco dei nomi validi.', $rep->rows()[0]['message']);

$rep = new CsvImportReport();
row($v, 11, ['2025', 'Società Beta', '5'], $rep);
check('ufficio ambiguo', 'relation_ambiguous', $rep->rows()[0]['code']);
check('ambiguo: dice quanti', true, strpos($rep->rows()[0]['message'], 'esistono 2 contenuti') !== false);

// più errori nella stessa riga: tutti segnalati
$rep = new CsvImportReport();
row($v, 12, ['x', 'Nessuno', 'y'], $rep);
check('tutti gli errori della riga', 3, $rep->errorCount());

$vv = newValidator();
$H2 = array_merge($H, ['Tipologia', 'Funzioni attribuite', 'Note', 'Data inizio', 'Sito', 'Rappresentanti']);
$rep = new CsvImportReport();
$vv->setHeaders($H2, $rep);

// selezione
$rep = new CsvImportReport();
$res = row($vv, 2, [y(), 'Alfa S.p.A.', '5', 'Diretta'], $rep);
check('selezione per nome', ['0'], $res['values']['tipologia']);
$res = row($vv, 3, [y(), 'Alfa S.p.A.', '5', 'indiretta'], $rep);
check('selezione per nome senza maiuscole', ['1'], $res['values']['tipologia']);
$res = row($vv, 4, [y(), 'Alfa S.p.A.', '5', '1'], $rep);
check('selezione per identificatore', ['1'], $res['values']['tipologia']);
check('anteprima selezione col nome', 'Indiretta', $res['display']['tipologia']);
check('nessun errore sulle selezioni valide', false, $rep->hasErrors());
$rep = new CsvImportReport();
row($vv, 5, [y(), 'Alfa S.p.A.', '5', 'Controllata'], $rep);
check('selezione non valida', 'selection_invalid', $rep->rows()[0]['code']);
check('selezione: mostra le opzioni', 'Riga 5 · Tipologia: «Controllata» non è tra i valori ammessi: Diretta, Indiretta.', $rep->rows()[0]['message']);
$rep = new CsvImportReport();
row($vv, 6, [y(), 'Alfa S.p.A.', '5', 'Diretta|Indiretta'], $rep);
check('selezione singola: due valori = errore', 'selection_too_many', $rep->rows()[0]['code']);

// date, testo, url
$rep = new CsvImportReport();
row($vv, 7, [y(), 'Alfa S.p.A.', '5', '', '', '', '31/02/2025'], $rep);
check('data inesistente', 'date_invalid', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = row($vv, 8, [y(), 'Alfa S.p.A.', '5', '', str_repeat('x', 256)], $rep);
check('stringa oltre il massimo', 'text_too_long', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = row($vv, 9, [y(), 'Alfa S.p.A.', '5', '', '<script>alert(1)</script>'], $rep);
check('HTML resta testo', '<script>alert(1)</script>', $res['values']['funzioni_attribuite']);
$rep = new CsvImportReport();
row($vv, 10, [y(), 'Alfa S.p.A.', '5', '', '', '', '', 'javascript:alert(1)'], $rep);
check('url pericoloso', 'url_invalid', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = row($vv, 11, [y(), 'Alfa S.p.A.', '5', '', '', "riga1\nriga2", '28/02/2025', 'https://example.org'], $rep);
check('testo lungo con a capo', "riga1\nriga2", $res['values']['note']);
check('data convertita', mktime(0, 0, 0, 2, 28, 2025), $res['values']['inizio']);
check('anteprima data', '28/02/2025', $res['display']['inizio']);

// relazione con virgola nel nome: prima il match esatto dell'intera cella (R7)
$rep = new CsvImportReport();
$res = row($vv, 12, [y(), 'Alfa S.p.A.', '5', '', '', '', '', '', 'Rossi, Bianchi & C.'], $rep);
check('nome con virgola: match esatto', [40], $res['values']['rappresentanti']);
$rep = new CsvImportReport();
$res = row($vv, 13, [y(), 'Alfa S.p.A.', '5', '', '', '', '', '', 'Mario|Luigi'], $rep);
check('più valori separati da |', [50, 51], $res['values']['rappresentanti']);
$rep = new CsvImportReport();
$res = row($vv, 14, [y(), 'Alfa S.p.A.', '5', '', '', '', '', '', 'Mario|Mario'], $rep);
check('doppioni nella cella: unificati', [50], $res['values']['rappresentanti']);
$rep = new CsvImportReport();
row($vv, 15, [y(), 'Alfa S.p.A.', '5', '', '', '', '', '', 'Mario|Nessuno'], $rep);
check('un elemento non trovato = errore', 'relation_none', $rep->rows()[0]['code']);
check('errore nomina l\'elemento', true, strpos($rep->rows()[0]['message'], 'Nessuno') !== false);
// organizzazione: maxItems 1
$rep = new CsvImportReport();
row($vv, 16, [y(), 'Mario|Luigi', '5'], $rep);
check('più elementi del massimo', 'relation_too_many', $rep->rows()[0]['code']);

// ===== tag
$vt = newValidator();
$Ht = array_merge($H, ['Licenza']);
$rep = new CsvImportReport();
$vt->setHeaders($Ht, $rep);
$res = row($vt, 2, ['2001', 'Alfa S.p.A.', '5', 'CC0'], $rep);
check('tag per nome', [51], $res['values']['licenza']);
check('tag: anteprima col percorso', 'CC0', $res['display']['licenza']);
$res = row($vt, 3, ['2002', 'Alfa S.p.A.', '5', 'CC0|CC-BY'], $rep);
check('più tag separati da |', [51, 54], $res['values']['licenza']);
$res = row($vt, 4, ['2003', 'Alfa S.p.A.', '5', 'Dati/Aperta'], $rep);
check('tag per percorso', [53], $res['values']['licenza']);
$res = row($vt, 5, ['2004', 'Alfa S.p.A.', '5', ''], $rep);
check('tag vuoto (facoltativo)', [], $res['values']['licenza']);
check('nessun errore sui tag validi', false, $rep->hasErrors());
$rep = new CsvImportReport();
row($vt, 6, ['2005', 'Alfa S.p.A.', '5', 'Inventato'], $rep);
check('tag non trovato', 'tag_none', $rep->rows()[0]['code']);
check('messaggio tag non trovato', 'Riga 6 · Licenza: non trovo «Inventato» tra le voci ammesse. Controlla l\'elenco dei valori ammessi.', $rep->rows()[0]['message']);
$rep = new CsvImportReport();
row($vt, 7, ['2006', 'Alfa S.p.A.', '5', 'Aperta'], $rep);
check('tag ambiguo', 'tag_ambiguous', $rep->rows()[0]['code']);
check('ambiguo: dice dove e cosa scrivere', 'Riga 7 · Licenza: «Aperta» esiste in 2 punti: Aperta, Dati/Aperta. Scrivi il percorso, per esempio Aperta.', $rep->rows()[0]['message']);
$rep = new CsvImportReport();
row($vt, 8, ['2007', 'Alfa S.p.A.', '5', 'CC0|CC-BY|Dati/Aperta'], $rep);
check('più tag del massimo', 'tag_too_many', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
row($vt, 9, ['2008', 'Alfa S.p.A.', '5', 'CC0|Inventato'], $rep);
check('un tag non trovato tra più: errore con quel valore', true, strpos($rep->rows()[0]['message'], 'Inventato') !== false);
$rep = new CsvImportReport();
$res = row($vt, 10, ['2009', 'Alfa S.p.A.', '5', 'CC0|CC0'], $rep);
check('tag doppi nella cella: unificati', [51], $res['values']['licenza']);

// ===== testo formattato
$vr = newValidator();
$rep = new CsvImportReport();
$vr->setHeaders(array_merge($H, ['Descrizione']), $rep);
$res = row($vr, 2, ['2011', 'Alfa S.p.A.', '5', '<p>Testo con <strong>grassetto</strong></p>'], $rep);
check('HTML accettato', 'ok', $res['status']);
check('HTML: testo semplice per il confronto', 'Testo con grassetto', $res['values']['descrizione']['plain']);
check('HTML: markup conservato', true, strpos($res['values']['descrizione']['html'], '<strong>grassetto</strong>') !== false);
$res = row($vr, 3, ['2012', 'Alfa S.p.A.', '5', "Riga uno\n\nRiga due"], $rep);
check('testo semplice: paragrafi', '<p>Riga uno</p><p>Riga due</p>', $res['values']['descrizione']['html']);
check('anteprima del testo', 'Riga uno Riga due', $res['display']['descrizione']);
$res = row($vr, 4, ['2013', 'Alfa S.p.A.', '5', '<p></p>'], $rep);
check('HTML senza testo: come vuoto', '', $res['values']['descrizione']);
check('nessun errore sui testi validi', false, $rep->hasErrors());
$rep = new CsvImportReport();
row($vr, 5, ['2014', 'Alfa S.p.A.', '5', '<p>ciao</p><script>alert(1)</script>'], $rep);
check('script: errore', 'richtext_forbidden', $rep->rows()[0]['code']);
check('script: messaggio', 'Riga 5 · Descrizione: il testo contiene elementi non ammessi (script). Toglili o sostituiscili e ricarica il file.', $rep->rows()[0]['message']);
$rep = new CsvImportReport();
row($vr, 6, ['2015', 'Alfa S.p.A.', '5', '<a href="javascript:alert(1)">x</a>'], $rep);
check('link javascript: errore', 'richtext_forbidden', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
row($vr, 7, ['2016', 'Alfa S.p.A.', '5', '<img src="x.png">'], $rep);
check('immagine: errore', 'richtext_media', $rep->rows()[0]['code']);

// righe con più celle dell'intestazione
$v3 = newValidator();
$rep = new CsvImportReport();
$v3->setHeaders($H, $rep);
row($v3, 2, ['2025', 'Alfa S.p.A.', '5', 'avanzo'], $rep);
check('celle in più con contenuto', 'row_too_many_cells', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = row($v3, 3, ['2025', 'Alfa S.p.A.', '5', '', ''], $rep);
check('celle in più vuote: ok', 'ok', $res['status']);
$rep = new CsvImportReport();
$res = row($v3, 4, ['2025', 'Alfa S.p.A.'], $rep);
check('celle mancanti: l\'obbligatorio manca', 'error', $res['status']);

// righe duplicate dentro il file (stessa chiave)
$v4 = newValidator();
$rep = new CsvImportReport();
$v4->setHeaders($H, $rep);
row($v4, 2, ['2025', 'Alfa S.p.A.', '5'], $rep);
$res = row($v4, 3, ['2025', ' ALFA s.p.a.', '7'], $rep);
check('stessa chiave: errore sulla seconda', 'error', $res['status']);
check('duplicato: codice', 'duplicate_row', $rep->rows()[0]['code']);
check('duplicato: messaggio', 'Riga 3: stessa riga della 2.', $rep->rows()[0]['message']);
$rep = new CsvImportReport();
$res = row($v4, 4, ['2024', 'Alfa S.p.A.', '5'], $rep);
check('anno diverso: nessun duplicato', 'ok', $res['status']);
// una riga con errore non "occupa" la chiave
$v5 = newValidator();
$rep = new CsvImportReport();
$v5->setHeaders($H, $rep);
row($v5, 2, ['2025', 'Alfa S.p.A.', 'x'], $rep);
$rep2 = new CsvImportReport();
$res = row($v5, 3, ['2025', 'Alfa S.p.A.', '5'], $rep2);
check('riga con errore non blocca la successiva', 'ok', $res['status']);

// il resolver è chiamato una volta sola per nome ripetuto? (memoria per richiesta: compito del resolver, non del validatore)
// chiavi: tipi di dato per ExistingRowMatcher
check('tipi per attributo', ['anno' => 'ezinteger', 'organizzazione' => 'ezobjectrelationlist'], array_intersect_key(newValidator()->types(), ['anno' => 1, 'organizzazione' => 1]));

// ===== il modello scaricato: "Nome [identificatore]" e sempre accettato dal controllo
$dup = [
    d('anno', 'ezinteger', 'Anno', true),
    d('amministratori_societa', 'ezmatrix', 'Dati incarichi amministratore'),
    d('amministratori_societa_url', 'ezurl', 'Dati incarichi amministratore'),
    d('uno', 'ezstring', 'Dato'),
    d('due', 'ezstring', 'dato'),
    d('tre', 'ezstring', 'due'),
];
$labels = CsvRowValidator::headerLabels($dup);
check('intestazione: nome + identificatore', 'Dati incarichi amministratore [amministratori_societa_url]', $labels['amministratori_societa_url']);
check('non importabile: nessuna intestazione', false, isset($labels['amministratori_societa']));
check('obbligatorio con asterisco', 'Anno [anno] *', $labels['anno']);
check('nomi uguali: restano distinti dall\'identificatore', true, $labels['uno'] !== $labels['due']);
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('il modello generato è accettato (anche con nomi doppi e nome = identificatore di un altro)', true, $v->setHeaders(array_values($labels), $rep));
check('nessun avviso né errore di colonna', 0, $rep->warningCount() + $rep->errorCount());
// il nome si può modificare: conta l'identificatore
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('nome modificato, identificatore giusto: ok', true, $v->setHeaders(['Anno di riferimento [anno]', 'Mio nome [uno]', 'x [due]', 'y [tre]'], $rep));
// identificatore inesistente: avviso, colonna ignorata
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('identificatore inesistente: colonna ignorata con avviso', true, $v->setHeaders(['Anno [anno]', 'Boh [inesistente]'], $rep));
check('identificatore inesistente: un avviso', 1, $rep->warningCount());
// identificatore di un campo non importabile: ignorato
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
$v->setHeaders(['Anno [anno]', 'Tabella [amministratori_societa]'], $rep);
check('identificatore di un campo non importabile: avviso', 1, $rep->warningCount());
// resta accettato il solo nome o il solo identificatore
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('solo identificatore ancora accettato', true, $v->setHeaders(['anno', 'amministratori_societa_url'], $rep));
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('stesso nome di un campo non importabile: non ambiguo', true, $v->setHeaders(['Anno', 'Dati incarichi amministratore'], $rep));
// due colonne dello stesso campo (nome e identificatore): duplicata
$v = new CsvRowValidator($dup, new FakeResolver());
$rep = new CsvImportReport();
check('stesso campo due volte: errore', false, $v->setHeaders(['Anno [anno]', 'anno'], $rep));
check('stesso campo due volte: codice', 'column_duplicate', $rep->rows()[0]['code']);

// attributo nascosto al redattore: la colonna è ignorata (avviso) e il valore non entra mai nella riga
$hid = [d('anno', 'ezinteger', 'Anno', true), array_merge(d('riservato', 'ezstring', 'Riservato'), ['hidden' => true])];
$v = new CsvRowValidator($hid, new FakeResolver());
$rep = new CsvImportReport();
check('colonna di campo nascosto: ignorata con avviso', true, $v->setHeaders(['Anno', 'Riservato'], $rep));
check('un avviso', 1, $rep->warningCount());
$rep = new CsvImportReport();
$res = $v->validate(2, ['2025', 'valore da non scrivere'], $rep);
check('il valore del campo nascosto non entra', ['anno' => '2025'], $res['values']);
check('nel modello non c\'è', false, isset(CsvRowValidator::headerLabels($hid)['riservato']));
$rep = new CsvImportReport();
$v = new CsvRowValidator($hid, new FakeResolver());
check('identificatore del campo nascosto tra parentesi: ignorato', 1, (function () use ($v, $rep) { $v->setHeaders(['Anno [anno]', 'x [riservato]'], $rep); return $rep->warningCount(); })());

// ===== sì/no (ezboolean)
$bv = new CsvRowValidator([d('anno', 'ezinteger', 'Anno', true), d('attivo', 'ezboolean', 'Attivo'), d('pubblico', 'ezboolean', 'Pubblico', true)], new FakeResolver());
$bv->setKeyColumns(['anno']);
$rep = new CsvImportReport();
check('boolean: intestazioni', true, $bv->setHeaders(['Anno', 'Attivo', 'Pubblico'], $rep));
check('boolean: tipo registrato', 'ezboolean', $bv->types()['attivo']);
$rep = new CsvImportReport();
$res = $bv->validate(2, ['2025', 'Sì', 'no'], $rep);
check('boolean: riga ok', 'ok', $res['status']);
check('boolean: valori canonici', ['anno' => '2025', 'attivo' => '1', 'pubblico' => '0'], $res['values']);
check('boolean: display leggibile', ['Sì', 'No'], [$res['display']['attivo'], $res['display']['pubblico']]);
$rep = new CsvImportReport();
$res = $bv->validate(3, ['2026', '', 'sì'], $rep);
check('boolean facoltativo vuoto: ok e non specificato', ['ok', ''], [$res['status'], $res['values']['attivo']]);
$rep = new CsvImportReport();
$res = $bv->validate(4, ['2027', 'sì', ''], $rep);
check('boolean obbligatorio vuoto: errore', 'error', $res['status']);
check('boolean obbligatorio vuoto: codice', 'required', $rep->rows()[0]['code']);
$rep = new CsvImportReport();
$res = $bv->validate(5, ['2028', 'forse', 'sì'], $rep);
check('boolean non valido: errore', 'error', $res['status']);
check('boolean non valido: codice', 'boolean_invalid', $rep->rows()[0]['code']);
check('boolean non valido: messaggio chiaro', true, strpos(CsvImportMessages::text('boolean_invalid', ['riga' => 5, 'colonna' => 'Attivo', 'valore' => 'forse']), 'sì') !== false);

done();
