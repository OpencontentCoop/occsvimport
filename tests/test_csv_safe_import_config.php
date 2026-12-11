<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_safe_import_config.php
 *
 * TemplateUrl[<classe>]: indirizzo di un modello alternativo al CSV scaricabile (solo https).
 * Limite di oggetti per relazione (openpa.ini [AttributeHandlers] MaxRelations[classe/attributo]).
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/SafeImportConfig.php';

// --- TemplateUrl: normalizzazione ---
$config = SafeImportConfig::normalize([
    'EnabledClasses' => ['a'],
    'ImportKey' => ['a' => 'title'],
    'TemplateUrl' => [
        'a' => 'https://docs.google.com/spreadsheets/d/abc/copy',
        'b' => 'http://example.org/modello',
        'c' => 'javascript:alert(1)',
        'd' => '',
        'e' => '  https://example.org/modello  ',
        'f' => 'https://',
        'g' => 'data:text/html;base64,AAAA',
        'h' => 'https://example.org/con spazio',
        'i' => 'HTTPS://example.org/maiuscolo',
    ],
]);
check('TemplateUrl valido https', 'https://docs.google.com/spreadsheets/d/abc/copy', $config['TemplateUrl']['a']);
check('TemplateUrl http scartato', false, isset($config['TemplateUrl']['b']));
check('TemplateUrl javascript: scartato', false, isset($config['TemplateUrl']['c']));
check('TemplateUrl vuoto scartato', false, isset($config['TemplateUrl']['d']));
check('TemplateUrl: spazi ai bordi tolti', 'https://example.org/modello', $config['TemplateUrl']['e']);
check('TemplateUrl senza host scartato', false, isset($config['TemplateUrl']['f']));
check('TemplateUrl data: scartato', false, isset($config['TemplateUrl']['g']));
check('TemplateUrl con spazio interno scartato', false, isset($config['TemplateUrl']['h']));
check('TemplateUrl schema in maiuscolo accettato', 'HTTPS://example.org/maiuscolo', $config['TemplateUrl']['i']);

check('templateUrl(): classe configurata', 'https://docs.google.com/spreadsheets/d/abc/copy', SafeImportConfig::templateUrl($config, 'a'));
check('templateUrl(): classe senza url', null, SafeImportConfig::templateUrl($config, 'zzz'));
check('templateUrl(): url scartato', null, SafeImportConfig::templateUrl($config, 'b'));

$empty = SafeImportConfig::normalize([]);
check('senza TemplateUrl: elenco vuoto', [], $empty['TemplateUrl']);

// il resto della configurazione non cambia
check('EnabledClasses invariato', ['a'], $config['EnabledClasses']);
check('ImportKey invariato', ['a' => ['title']], $config['ImportKey']);

// --- MaxRelations ---
$map = ['c/a' => '1', 'c/b' => '0', 'c/x' => 'abc', 'c/n' => '-3', 'd/a' => '2', 'c/f' => '1.5'];
check('maxRelationsFor: limite 1', 1, SafeImportConfig::maxRelationsFor($map, 'c', 'a'));
check('maxRelationsFor: 0 = nessun limite', 0, SafeImportConfig::maxRelationsFor($map, 'c', 'b'));
check('maxRelationsFor: valore non numerico = nessun limite', 0, SafeImportConfig::maxRelationsFor($map, 'c', 'x'));
check('maxRelationsFor: negativo = nessun limite', 0, SafeImportConfig::maxRelationsFor($map, 'c', 'n'));
check('maxRelationsFor: decimale = nessun limite', 0, SafeImportConfig::maxRelationsFor($map, 'c', 'f'));
check('maxRelationsFor: altra classe', 2, SafeImportConfig::maxRelationsFor($map, 'd', 'a'));
check('maxRelationsFor: attributo senza voce', 0, SafeImportConfig::maxRelationsFor($map, 'c', 'zzz'));
check('maxRelationsFor: mappa vuota', 0, SafeImportConfig::maxRelationsFor([], 'c', 'a'));

done();
