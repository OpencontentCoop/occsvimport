<?php
/**
 * Helper minimo per i test standalone (logica pura, nessun kernel eZ).
 * Uso: require __DIR__ . '/csv_test_helper.php'; check(...); done();
 */

date_default_timezone_set('Europe/Rome');

$GLOBALS['csvTestPassed'] = 0;
$GLOBALS['csvTestFailed'] = 0;

function check($label, $expected, $actual)
{
    if ($expected === $actual) {
        $GLOBALS['csvTestPassed']++;
        return;
    }
    $GLOBALS['csvTestFailed']++;
    echo "FAIL $label\n  atteso:   " . var_export($expected, true) . "\n  ottenuto: " . var_export($actual, true) . "\n";
}

function done()
{
    $p = $GLOBALS['csvTestPassed'];
    $f = $GLOBALS['csvTestFailed'];
    echo ($f === 0 ? 'OK' : 'FALLITO') . " ($p passati, $f falliti)\n";
    exit($f === 0 ? 0 : 1);
}
