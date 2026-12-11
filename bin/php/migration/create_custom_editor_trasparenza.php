<?php

/**
 * Popola il ruolo "Editor Trasparenza Trentino" con i permessi sulle classi custom
 * dell'albero Amministrazione trasparente (solo eliminare e nascondere).
 *
 * Involucro manuale: la logica sta in BootstrapItaliaInstallerUtils::syncEditorTrasparenzaTrentino
 * (openpa_bootstrapitalia), la stessa che esegue il modulo installer trasparenza-trentino.
 * Non tocca il ruolo "Editor Trasparenza", che resta quello standard di trasparenza-c1.
 *
 * Uso: php extension/occsvimport/bin/php/migration/create_custom_editor_trasparenza.php -s<siteaccess> [--dry-run]
 */

require 'autoload.php';

$script = eZScript::instance([
    'description' => "Popola il ruolo Editor Trasparenza Trentino",
    'use-session' => false,
    'use-extensions' => true,
    'use-modules' => false,
    'debug-timing' => true,
]);

$optionsConfigList = [
    [
        'identifier' => 'dry-run',
        'config' => '[dry-run]',
        'help' => 'Stampa le classi custom trovate senza scrivere nulla',
    ],
];
$configs = array_column($optionsConfigList, 'config');
sort($configs);
$optionsHelp = [];
foreach ($optionsConfigList as $optionsConfig) {
    $optionsHelp[$optionsConfig['identifier']] = $optionsConfig['help'];
}
ksort($optionsHelp);

$script->startup();
$options = $script->getOptions(implode('', $configs), '', $optionsHelp);
$script->initialize();
$cli = eZCLI::instance();
try {
    if (!class_exists('BootstrapItaliaInstallerUtils')
        || !method_exists('BootstrapItaliaInstallerUtils', 'syncEditorTrasparenzaTrentino')) {
        throw new Exception('openpa_bootstrapitalia non aggiornato: manca BootstrapItaliaInstallerUtils::syncEditorTrasparenzaTrentino');
    }

    $dryRun = (bool)$options['dry-run'];
    BootstrapItaliaInstallerUtils::syncEditorTrasparenzaTrentino(null, $dryRun);

    $role = eZRole::fetchByName(BootstrapItaliaInstallerUtils::TRASPARENZA_TRENTINO_ROLE);
    $group = eZContentObject::fetchByRemoteID('editors_trasparenza');
    if ($dryRun) {
        if (!$group instanceof eZContentObject) {
            $cli->warning('Gruppo editors_trasparenza non trovato (il ruolo non verrebbe assegnato)');
        }
    } elseif ($role instanceof eZRole && $group instanceof eZContentObject) {
        $cli->output('Assegno il ruolo al gruppo Editors Amministrazione Trasparente');
        $role->assignToUser($group->attribute('id'));
        eZCache::clearByID(['user_info_cache']);
        eZDB::instance()->query('DELETE FROM ezdfsfile_cache WHERE name LIKE \'%user-info%\'');
    } else {
        $cli->error('Gruppo editors_trasparenza non trovato: ruolo non assegnato');
    }
} catch (Throwable $e) {
    $cli->error($e->getMessage());
}
$script->shutdown();
