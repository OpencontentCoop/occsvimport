<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_class_importability.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/ClassImportability.php';

function attr($id, $type, $required = false) { return ['identifier' => $id, 'type' => $type, 'required' => $required]; }

// tutti i tipi supportati
$r = ClassImportability::evaluate([
    attr('a', 'ezstring', true), attr('b', 'eztext'), attr('c', 'ezinteger', true), attr('d', 'ezfloat'),
    attr('e', 'ezdate'), attr('f', 'ezurl'), attr('g', 'ezselection'), attr('h', 'ezobjectrelation'), attr('i', 'ezobjectrelationlist', true),
]);
check('tutti supportati: importabile', true, $r['importable']);
check('nessun bloccante', [], $r['blocking']);
check('nessun ignorato', [], $r['ignored']);

// obbligatorio non supportato: blocca
$r = ClassImportability::evaluate([attr('a', 'ezstring', true), attr('comune', 'openpacomuniitaliani', true)]);
check('obbligatorio non supportato: non importabile', false, $r['importable']);
check('bloccante elencato', ['comune'], $r['blocking']);
check('motivo leggibile', true, strpos($r['reasons'][0], 'comune') !== false && strpos($r['reasons'][0], 'openpacomuniitaliani') !== false);

// facoltativo non supportato: ignorato
$r = ClassImportability::evaluate([attr('a', 'ezstring', true), attr('rev', 'openpareverserelationlist'), attr('m', 'ezmatrix')]);
check('facoltativi non supportati: importabile', true, $r['importable']);
check('ignorati', ['rev', 'm'], $r['ignored']);

// ezdatetime NON è supportato nella v1 (nessun formato definito per l'ora)
check('ezdatetime obbligatorio blocca', false, ClassImportability::evaluate([attr('x', 'ezdatetime', true)])['importable']);
check('ezdatetime facoltativo ignorato', ['x'], ClassImportability::evaluate([attr('x', 'ezdatetime')])['ignored']);

// file, immagini, tag, ricchi: non supportati
foreach (['ezbinaryfile', 'ezimage', 'ezmedia', 'ezgmaplocation', 'ezmatrix', 'ezemail', 'ezuser'] as $t) {
    check("$t obbligatorio blocca", false, ClassImportability::evaluate([attr('x', $t, true)])['importable']);
}

// classe senza attributi
check('nessun attributo: non importabile', false, ClassImportability::evaluate([])['importable']);

// descrittore reale di partecipazione_societaria (letto dal DB locale il 2026-11-27)
$real = [
    attr('anno', 'ezinteger', true), attr('organizzazione', 'ezobjectrelationlist', true), attr('tipologia', 'ezselection'),
    attr('funzioni_attribuite', 'ezstring'), attr('percentuale_partecipazione', 'ezfloat', true), attr('partecipazione', 'ezselection'),
    attr('durata_impegno', 'ezdate'), attr('onere_complessivo', 'ezinteger'), attr('numero_rappresentanti', 'ezinteger'),
    attr('amministratori_ente_locale', 'ezmatrix'), attr('rappresentante', 'ezobjectrelationlist'), attr('amministratori_societa', 'ezmatrix'),
    attr('amministratori_societa_url', 'ezurl'), attr('bilanci_recenti', 'ezmatrix'), attr('url', 'ezurl'),
    attr('data_di_inizio_partecipazione', 'ezdate'), attr('data_di_fine_partecipazione', 'ezdate'),
];
$r = ClassImportability::evaluate($real, ['anno', 'organizzazione']);
check('partecipazione_societaria importabile', true, $r['importable']);
check('le 3 matrici ignorate', ['amministratori_ente_locale', 'amministratori_societa', 'bilanci_recenti'], $r['ignored']);

// chiave: deve esistere ed essere di un tipo supportato
check('chiave inesistente blocca', false, ClassImportability::evaluate($real, ['anno', 'boh'])['importable']);
check('chiave su tipo non supportato blocca', false, ClassImportability::evaluate($real, ['bilanci_recenti'])['importable']);
check('chiave vuota blocca', false, ClassImportability::evaluate($real, [])['importable']);
check('chiave null: nessun controllo', true, ClassImportability::evaluate($real, null)['importable']);

// attributi nascosti al redattore (categoria hidden): non si importano
$h = ClassImportability::evaluate([attr('a', 'ezstring', true), array_merge(attr('segreto', 'ezstring'), ['hidden' => true])]);
check('facoltativo nascosto: classe importabile', true, $h['importable']);
check('facoltativo nascosto: ignorato', ['segreto'], $h['ignored']);
$h = ClassImportability::evaluate([attr('a', 'ezstring', true), array_merge(attr('segreto', 'ezstring', true), ['hidden' => true])]);
check('obbligatorio nascosto: classe NON importabile', false, $h['importable']);
check('obbligatorio nascosto: bloccante', ['segreto'], $h['blocking']);
check('obbligatorio nascosto: motivo', true, strpos($h['reasons'][0], 'nascosto') !== false);
check('chiave su campo nascosto: non importabile', false, ClassImportability::evaluate([array_merge(attr('k', 'ezstring'), ['hidden' => true])], ['k'])['importable']);
check('isImportable: supportato e visibile', true, ClassImportability::isImportable(attr('x', 'ezstring')));
check('isImportable: nascosto', false, ClassImportability::isImportable(array_merge(attr('x', 'ezstring'), ['hidden' => true])));
check('isImportable: tipo non supportato', false, ClassImportability::isImportable(attr('x', 'ezmatrix')));
check('isSupported', true, ClassImportability::isSupported('ezfloat'));
check('isSupported no', false, ClassImportability::isSupported('ezmatrix'));

// tag: supportati
check('eztags obbligatorio: importabile', true, ClassImportability::evaluate([attr('x', 'eztags', true)])['importable']);
check('eztags: isSupported', true, ClassImportability::isSupported('eztags'));
check('eztags come chiave', true, ClassImportability::evaluate([attr('x', 'eztags', true)], ['x'])['importable']);

check('ezxmltext obbligatorio: importabile', true, ClassImportability::evaluate([attr('x', 'ezxmltext', true)])['importable']);

// sì/no: supportato
check('ezboolean: isSupported', true, ClassImportability::isSupported('ezboolean'));
check('ezboolean obbligatorio: classe importabile', true, ClassImportability::evaluate([attr('x', 'ezboolean', true)])['importable']);
check('ezboolean: isImportable', true, ClassImportability::isImportable(attr('x', 'ezboolean')));

done();
