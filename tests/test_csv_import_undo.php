<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_import_undo.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/ImportUndo.php';

$t = 1700000000;
$objs = [['id' => 1, 'modified' => $t - 60], ['id' => 2, 'modified' => $t], ['id' => 3, 'modified' => $t + 5]];
$p = ImportUndo::plan($objs, $t, $t + 3600, 24);
check('non modificati rimovibili (anche modificati allo stesso istante)', [1, 2], $p['removable']);
check('modificato dopo: non si tocca', [3], $p['modified']);
check('non scaduto', false, $p['expired']);

$p = ImportUndo::plan($objs, $t, $t + 25 * 3600, 24);
check('oltre 24 ore: scaduto', true, $p['expired']);
check('scaduto: niente rimovibile', [], $p['removable']);
check('scaduto: niente modificato', [], $p['modified']);
check('esattamente 24 ore: ancora ok', false, ImportUndo::plan($objs, $t, $t + 24 * 3600, 24)['expired']);
check('un giorno e un secondo: scaduto', true, ImportUndo::plan($objs, $t, $t + 86400 + 1, 24)['expired']);
check('finestra di 48 ore: dopo 25 ore ancora ok', false, ImportUndo::plan($objs, $t, $t + 25 * 3600, 48)['expired']);

$p = ImportUndo::plan([], $t, $t + 10, 24);
check('elenco vuoto', ['removable' => [], 'modified' => [], 'expired' => false], $p);
check('id come interi', [5], ImportUndo::plan([['id' => '5', 'modified' => '10']], $t, $t + 10, 7)['removable']);

// ===== annullamento a lotti
check('esiste, pubblicato, non modificato: si toglie', 'remove', ImportUndo::classify(true, true, $t - 10, $t));
check('modificato dopo: non si tocca', 'modified', ImportUndo::classify(true, true, $t + 1, $t));
check('modificato esattamente alla fine: si toglie', 'remove', ImportUndo::classify(true, true, $t, $t));
check('già nel cestino: niente da fare', 'gone', ImportUndo::classify(true, false, $t - 10, $t));
check('non esiste più: niente da fare', 'gone', ImportUndo::classify(false, false, 0, $t));
check('già nel cestino ma modificato: gone vince', 'gone', ImportUndo::classify(true, false, $t + 99, $t));

$b = ImportUndo::nextBatch([1, 2, 3, 4, 5], 2);
check('lotto', [1, 2], $b['batch']);
check('resto', [3, 4, 5], $b['rest']);
$b = ImportUndo::nextBatch([1, 2], 50);
check('lotto più grande della coda', [[1, 2], []], [$b['batch'], $b['rest']]);
check('coda vuota', [[], []], array_values(ImportUndo::nextBatch([], 50)));
check('dimensione 0 vale 1', [1], ImportUndo::nextBatch([1, 2], 0)['batch']);
check('chiavi non sequenziali: riallineate', [7, 9], ImportUndo::nextBatch([5 => 7, 9 => 9, 11 => 4], 2)['batch']);
// scorrere tutta la coda a lotti: nessun id perso, nessun id doppio
$all = range(1, 2003); $seen = []; $q = $all; $n = 0;
while ($q) { $x = ImportUndo::nextBatch($q, 50); $seen = array_merge($seen, $x['batch']); $q = $x['rest']; $n++; }
check('2003 elementi in lotti da 50: tutti, nell\'ordine', $all, $seen);
check('numero di lotti', 41, $n);
check('si può iniziare entro 24 ore', true, ImportUndo::canStart($t, $t + 24 * 3600, 24));
check('non oltre', false, ImportUndo::canStart($t, $t + 24 * 3600 + 1, 24));


// ===== revisione finale: un contenuto esce dall'elenco dei creati solo se è davvero nel cestino (o non esiste più)
check('cestinato: esce dai creati', true, ImportUndo::isGoneAfterTrash('trashed'));
check('non esiste più: esce dai creati', true, ImportUndo::isGoneAfterTrash('missing'));
check('permesso negato: resta pubblicato, resta nei creati', false, ImportUndo::isGoneAfterTrash('forbidden'));
check('esito sconosciuto: resta nei creati', false, ImportUndo::isGoneAfterTrash('boh'));


// ===== revisione finale: annullamento, cosa fare dopo aver provato a cestinare
check('cestinato: tolto', 'removed', ImportUndo::undoAction('trashed'));
check('permesso negato: lasciato', 'left', ImportUndo::undoAction('forbidden'));
check('ha figli aggiunti da altri: lasciato, non si cestinano i loro contenuti', 'left', ImportUndo::undoAction('has_children'));
check('non esiste più: niente da fare', 'gone', ImportUndo::undoAction('missing'));
check('esito sconosciuto: nel dubbio lasciato', 'left', ImportUndo::undoAction('boh'));
check('con figli non è "uscito di scena" dopo verifica fallita', false, ImportUndo::isGoneAfterTrash('has_children'));

done();
