<?php
$Module = array('name' => 'OpenContent CSV Import');

$ViewList = array();
$ViewList['import'] = array(
    'script' => 'import.php',
    'single_post_actions' => array(
        'ImportButton' => 'Import',
        'UploadFileButton' => 'UploadFile',
        'SelectGoogleSpreadsheetButton' => 'SelectGoogleSpreadsheet'
    ),
    'params' => array('ParentNodeID')
);
$ViewList['export'] = array(
    'script' => 'export.php',
    'single_post_actions' => array(
        'ExportButton' => 'Export',
        'AddPseudoFieldButton' => 'AddPseudoField',
        'RemovePseudoFieldButton' => 'RemovePseudoField'
    ),
    'params' => array('NodeID')
);
$ViewList['configure'] = array(
    'script' => 'configure.php',
    'params' => array('ParentNodeID','ImportIdentifier'),
    'single_post_actions' => array(
        'UpdateGoogleSpreadsheetButton' => 'UpdateGoogleSpreadsheet',
        'ImportGoogleSpreadsheetButton' => 'ImportGoogleSpreadsheet',
    )
);
$ViewList['import_tag'] = array(
    'script' => 'import_tag.php',
    'default_navigation_part' => 'eztagsnavigationpart',
    'single_post_actions' => array(
        'ImportButton' => 'Import',        
        'SelectGoogleSpreadsheetButton' => 'SelectGoogleSpreadsheet',        
        'ImportGoogleSpreadsheetButton' => 'ImportGoogleSpreadsheet'
    ),
    'params' => array('ParentTagID')
);
$ViewList['history'] = array(
    'functions' => array('import'),
    'script' => 'history.php',
    'params' => array('ParentNodeID', 'ClassIdentifier')
);
$ViewList['validate'] = array(
    'functions' => array('safe_import'),
    'script' => 'validate.php',
    'params' => array()
);
$ViewList['confirm'] = array(
    'functions' => array('safe_import'),
    'script' => 'confirm.php',
    'params' => array()
);
$ViewList['status'] = array(
    'functions' => array('safe_import'),
    'script' => 'status.php',
    'params' => array()
);
$ViewList['undo'] = array(
    'functions' => array('safe_import'),
    'script' => 'undo.php',
    'params' => array()
);
$ViewList['error_report'] = array(
    'functions' => array('safe_import'),
    'script' => 'error_report.php',
    'params' => array()
);
$ViewList['template'] = array(
    'functions' => array('safe_import'),
    'script' => 'template.php',
    'params' => array()
);
$ViewList['valid_values'] = array(
    'functions' => array('safe_import'),
    'script' => 'valid_values.php',
    'params' => array()
);
$ViewList['classes'] = array(
    'functions' => array('safe_import'),
    'script' => 'classes.php',
    'params' => array()
);
$ViewList['value_counts'] = array(
    'functions' => array('safe_import'),
    'script' => 'value_counts.php',
    'params' => array()
);
$FunctionList = array();
$FunctionList['import'] = array();
$FunctionList['export'] = array();
$FunctionList['import_tag'] = array();
// flusso sicuro (controlla/conferma/annulla): policy separata, così le viste legacy e i loro permessi non cambiano
$FunctionList['safe_import'] = array();

?>
