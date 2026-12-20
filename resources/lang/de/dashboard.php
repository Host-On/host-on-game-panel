<?php

// Bridge für den i18next-Namespace "dashboard" des Frontends: der Laravel-
// FileLoader löst eine Übersetzungsgruppe zu lang/{locale}/{group}.php auf,
// während die Dashboard-Übersetzungen in dashboard/index.php und
// dashboard/account.php liegen. Das Zusammenführen hier hält den Namespace
// "dashboard" ladbar, bis ein eigener Loader das Verzeichnis-Layout behandelt;
// die Datei spiegelt exakt diese beiden Dateien.
return array_replace_recursive(
    require __DIR__.'/dashboard/index.php',
    require __DIR__.'/dashboard/account.php'
);
