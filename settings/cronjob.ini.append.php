<?php /* #?ini charset="utf-8"?

[CronjobSettings]
ExtensionDirectories[]=occsvimport

# pulizia dei dati scaduti dell'import massivo sicuro: sulle stesse parti che girano già per sqliimport
[CronjobPart-sqliimport_run]
Scripts[]=csvimport_purge.php

[CronjobPart-sqliimport_cleanup]
Scripts[]=csvimport_purge.php

*/ ?>
