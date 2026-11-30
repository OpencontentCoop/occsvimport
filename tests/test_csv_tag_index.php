<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_tag_index.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/CsvValueNormalizer.php';
require __DIR__ . '/../classes/import/TagIndex.php';

function row($id, $parent, $path, array $names, $main = 0) { return ['id' => $id, 'main' => $main, 'parent' => $parent, 'path' => $path, 'names' => $names]; }

// Albero: 377 Licenze (radice) / 378 CC0, 379 Aperta / 380 Dati / 381 Aperta   (due "Aperta" in rami diversi)
$rows = [
    row(377, 0, '/377/', ['ita-IT' => 'Licenze', 'eng-GB' => 'Licenses']),
    row(378, 377, '/377/378/', ['ita-IT' => 'CC0', 'eng-GB' => 'CC0']),
    row(379, 377, '/377/379/', ['ita-IT' => 'Aperta', 'eng-GB' => 'Open']),
    row(380, 377, '/377/380/', ['ita-IT' => 'Dati', 'eng-GB' => 'Data']),
    row(381, 380, '/377/380/381/', ['ita-IT' => 'Aperta', 'eng-GB' => 'Open data']),
    row(382, 380, '/377/380/382/', ['ita-IT' => 'Con / senza', 'eng-GB' => 'With/without']),
    row(383, 377, '/377/383/', ['ita-IT' => 'CC-BY 4.0', 'ita-PA' => 'https://example.org/vocab/ccby']),
    row(900, 377, '/377/900/', ['ita-IT' => 'Pubblico dominio'], 378),   // sinonimo di CC0
];
$ix = new TagIndex($rows, 377, true, 'ita-IT');

function r($ix, $t) { return $ix->resolve($t); }

// nome unico
check('nome unico', ['ok', 378], [r($ix, 'CC0')['status'], r($ix, 'CC0')['id']]);
check('nome senza maiuscole/spazi', 383, r($ix, '  cc-by   4.0 ')['id']);
check('nome in un\'altra lingua (inglese)', 379, r($ix, 'Open')['id']);
check('nome in inglese di un altro ramo', 381, r($ix, 'Open data')['id']);
check('identificativo URI (ita-PA)', 383, r($ix, 'https://example.org/vocab/ccby')['id']);
// sinonimo -> tag principale
check('sinonimo si risolve nel tag principale', 378, r($ix, 'Pubblico dominio')['id']);

// ambiguo: stesso nome in due punti
$a = r($ix, 'Aperta');
check('nome doppio: ambiguo', 'ambiguous', $a['status']);
check('nome doppio: 2 candidati', 2, $a['count']);
check('candidati con il percorso', ['Aperta', 'Dati/Aperta'], $a['candidates']);
// percorso risolve
check('percorso completo', 381, r($ix, 'Dati/Aperta')['id']);
check('percorso con spazi e maiuscole', 381, r($ix, ' dati / APERTA ')['id']);
// il nome contiene "/"
check('nome che contiene /', 382, r($ix, 'Con / senza')['id']);
check('nome che contiene / (inglese)', 382, r($ix, 'With/without')['id']);

// non trovato
check('non trovato', 'none', r($ix, 'Inventata')['status']);
check('vuoto', 'none', r($ix, '')['status']);
check('radice nascosta: non selezionabile', 'none', r($ix, 'Licenze')['status']);
check('percorso sbagliato', 'none', r($ix, 'Altro/Aperta')['status']);

// suffisso di percorso: il minimo che disambigua
$deep = [
    row(1, 0, '/1/', ['ita-IT' => 'Radice']),
    row(2, 1, '/1/2/', ['ita-IT' => 'A']),
    row(3, 2, '/1/2/3/', ['ita-IT' => 'B']),
    row(4, 3, '/1/2/3/4/', ['ita-IT' => 'Foglia']),
    row(5, 1, '/1/5/', ['ita-IT' => 'C']),
    row(6, 5, '/1/5/6/', ['ita-IT' => 'B']),
    row(7, 6, '/1/5/6/7/', ['ita-IT' => 'Foglia']),
];
$d = new TagIndex($deep, 1, true, 'ita-IT');
check('Foglia ambigua', 'ambiguous', $d->resolve('Foglia')['status']);
check('A/B/Foglia', 4, $d->resolve('A/B/Foglia')['id']);
check('C/B/Foglia', 7, $d->resolve('C/B/Foglia')['id']);
check('suffisso non basta', 'ambiguous', $d->resolve('B/Foglia')['status']);

// radice selezionabile
$ixr = new TagIndex($rows, 377, false, 'ita-IT');
check('radice selezionabile se non nascosta', 377, $ixr->resolve('Licenze')['id']);

// albero intero (radice 0)
$all = new TagIndex(array_merge($rows, [row(1, 0, '/1/', ['ita-IT' => 'Altro'])]), 0, false, 'ita-IT');
check('albero intero: trova tag di qualsiasi ramo', 1, $all->resolve('Altro')['id']);

// soli tag sotto la radice: quelli fuori non si vedono
$other = new TagIndex(array_merge($rows, [row(1, 0, '/1/', ['ita-IT' => 'Fuori'])]), 377, true, 'ita-IT');
check('tag fuori dal ramo non risolvibile', 'none', $other->resolve('Fuori')['status']);

// elenco dei valori ammessi
$e = $ix->entries();
check('elenco: percorsi relativi alla radice, in ordine', ['Aperta', 'CC-BY 4.0', 'CC0', 'Dati', 'Dati/Aperta', 'Dati/Con / senza'], $e);
check('elenco: non include sinonimi né la radice', false, in_array('Pubblico dominio', $e, true) || in_array('Licenze', $e, true));
check('elenco: numero di tag selezionabili', 6, count($e));
check('elenco contiene il percorso', true, in_array('Dati/Aperta', $e, true));
check('elenco ordinato', $e, (function ($x) { natcasesort($x); return array_values($x); })($e));

// nomi senza la lingua preferita: ripiego
$fb = new TagIndex([row(10, 0, '/10/', ['eng-GB' => 'Root']), row(11, 10, '/10/11/', ['eng-GB' => 'Only english'])], 10, true, 'ita-IT');
check('ripiego su un\'altra lingua', 11, $fb->resolve('Only english')['id']);
check('percorso mostrato con il ripiego', ['Only english'], $fb->entries());

// nome mostrato = lingua del sito
check('nome mostrato', 'CC-BY 4.0', $ix->label(383));
check('nome mostrato nel percorso', 'Dati/Aperta', $ix->label(381));

// radice NON al primo livello (come "Tipologia di documento", percorso /34/35/): bug trovato sui dati reali
$nested = [
    row(34, 0, '/34/', ['ita-IT' => 'Vocabolari']),
    row(35, 34, '/34/35/', ['ita-IT' => 'Tipi di documento']),
    row(36, 35, '/34/35/36/', ['ita-IT' => 'Delibera']),
    row(37, 35, '/34/35/37/', ['ita-IT' => 'Determina']),
    row(38, 36, '/34/35/36/38/', ['ita-IT' => 'Di giunta']),
    row(40, 34, '/34/40/', ['ita-IT' => 'Altro vocabolario']),
    row(41, 40, '/34/40/41/', ['ita-IT' => 'Delibera']),   // stesso nome ma fuori dal ramo
];
$n = new TagIndex($nested, 35, true, 'ita-IT');
check('radice annidata: tag sotto la radice trovato', 36, $n->resolve('Delibera')['id']);
check('radice annidata: il nome nello stesso nome fuori ramo non crea ambiguità', 'ok', $n->resolve('Delibera')['status']);
check('radice annidata: percorso relativo alla radice', 'Delibera/Di giunta', $n->label(38));
check('radice annidata: percorso', 38, $n->resolve('Delibera/Di giunta')['id']);
check('radice annidata: elenco senza ancestors né rami vicini', ['Delibera', 'Delibera/Di giunta', 'Determina'], $n->entries());
check('radice annidata: la radice nascosta non è selezionabile', 'none', $n->resolve('Tipi di documento')['status']);
check('radice annidata: un tag di un altro ramo non si trova', 'none', $n->resolve('Altro vocabolario')['status']);

done();
