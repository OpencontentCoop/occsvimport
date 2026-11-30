<?php
/**
 * Run: php extension/occsvimport/tests/test_csv_safe_import_queue_command.php
 */
require __DIR__ . '/csv_test_helper.php';
require __DIR__ . '/../classes/import/SafeImportQueue.php';

// il comando che lancia l'import in background: l'output normale si scarta, lo standard error NO
// (è dove il processo scrive il registro che il monitoraggio raccoglie: se si scarta, import_start/import_end non si vedono)
$c = SafeImportQueue::launchCommand('site_frontend', 0);
check('comando: lancia sqliimport_run sul siteaccess', true, strpos($c, "php runcronjobs.php -q -s'site_frontend' sqliimport_run") === 0);
check('comando: va in background', true, substr($c, -1) === '&');
check('comando: stdout scartato', true, strpos($c, '> /dev/null') !== false);
check('comando: stderr non scartato (né 2>&1 né 2>/dev/null)', false, (bool)preg_match('/2>\s*(&1|\/dev\/null)/', $c));
$d = SafeImportQueue::launchCommand('site_frontend', 20);
check('con ritardo: sleep e sottoshell', true, strpos($d, '(sleep 20; php runcronjobs.php') === 0);
check('con ritardo: stderr non scartato', false, (bool)preg_match('/2>\s*(&1|\/dev\/null)/', $d));
check('il siteaccess è sempre quotato', true, strpos(SafeImportQueue::launchCommand("a'; rm -rf /", 0), "'a'\\''; rm -rf /'") !== false);
done();
