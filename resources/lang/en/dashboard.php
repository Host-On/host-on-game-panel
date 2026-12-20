<?php

// Bridge for the front-end i18next namespace "dashboard": the standard Laravel
// FileLoader resolves a translation group to lang/{locale}/{group}.php, while
// the dashboard translations live in dashboard/index.php and dashboard/account.php.
// Merging them here keeps the "dashboard" namespace loadable until a custom
// loader handles the directory layout; it mirrors exactly those two files.
return array_replace_recursive(
    require __DIR__.'/dashboard/index.php',
    require __DIR__.'/dashboard/account.php'
);
