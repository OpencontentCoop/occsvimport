<?php /* #?ini charset="utf-8"?

[ImportSettings]
AvailableSourceHandlers[]=csvimporthandler
AvailableSourceHandlers[]=csvimporthandlerlotto
AvailableSourceHandlers[]=csvimportvalidatedhandler
AvailableSourceHandlers[]=googlespreadsheetimporthandler
AvailableSourceHandlers[]=ocmimporthandler
AvailableSourceHandlers[]=prefixedcsvimporthandler
RobotUserID=14

[csvimporthandler-HandlerSettings]
Enabled=true
Name=CSV Import Handler
ClassName=CSVImportHandler
Debug=enabled
DefaultParentNodeID=2

[csvimporthandlerlotto-HandlerSettings]
Enabled=true
Name=CSV Import Handler Lotto
ClassName=CSVImportHandlerLotto
Debug=enabled
DefaultParentNodeID=2

[csvimportvalidatedhandler-HandlerSettings]
Enabled=true
Name=CSV Import Handler (controllato)
ClassName=CSVImportValidatedHandler
Debug=enabled
DefaultParentNodeID=2

[googlespreadsheetimporthandler-HandlerSettings]
Enabled=true
Name=Google Spreadsheet Import Handler
ClassName=OCGoogleSpreadsheetImportHandler
Debug=enabled
DefaultParentNodeID=2

[ocmimporthandler-HandlerSettings]
Enabled=true
Name=Assistente Migrazione
ClassName=OCMImportHandler
Debug=enabled

[prefixedcsvimporthandler-HandlerSettings]
Enabled=true
Name=CSV Import Handler (with parent prefix)
ClassName=PrefixedCSVImportHandler
Debug=enabled
DefaultParentNodeID=2

*/ ?>
