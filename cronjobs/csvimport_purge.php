<?php
/**
 * Pulizia dello stato scaduto dell'import massivo sicuro (CSV decodificati e file annotati con dati personali,
 * risultati oltre la finestra di annullamento). Senza questo passaggio la pulizia avverrebbe solo quando qualcuno
 * esegue un nuovo controllo o una nuova conferma sullo stesso ente: se nessuno lo fa più, i dati resterebbero.
 *
 * Si aggancia alle parti `sqliimport_run` e `sqliimport_cleanup` (vedi settings/cronjob.ini.append.php), che
 * girano già su tutti i tenant: nessuna voce nuova da schedulare.
 */
$purged = SafeImportStore::purgeExpired(SafeImportConfig::fromIni());
if ($purged > 0 && isset($cli) && is_object($cli)) {
    $cli->output('csvimport: ripuliti ' . $purged . ' controlli scaduti');
}
