<?php

return [
    'notices' => [
        'created' => 'Ein neues Nest, :name, wurde erfolgreich erstellt.',
        'deleted' => 'Das angeforderte Nest wurde erfolgreich aus dem Panel gelöscht.',
        'updated' => 'Die Konfigurationsoptionen des Nests wurden erfolgreich aktualisiert.',
    ],
    'eggs' => [
        'notices' => [
            'imported' => 'Dieses Egg und die zugehörigen Variablen wurden erfolgreich importiert.',
            'updated_via_import' => 'Dieses Egg wurde mit der bereitgestellten Datei aktualisiert.',
            'deleted' => 'Das angeforderte Egg wurde erfolgreich aus dem Panel gelöscht.',
            'updated' => 'Die Egg-Konfiguration wurde erfolgreich aktualisiert.',
            'script_updated' => 'Das Egg-Installationsskript wurde aktualisiert und wird bei jeder Serverinstallation ausgeführt.',
            'egg_created' => 'Ein neues Egg wurde erfolgreich gelegt. Starte alle laufenden Daemons neu, damit das neue Egg verfügbar wird.',
        ],
    ],
    'variables' => [
        'notices' => [
            'variable_deleted' => 'Die Variable „:variable“ wurde gelöscht und steht den Servern nach deren Neuaufbau nicht mehr zur Verfügung.',
            'variable_updated' => 'Die Variable „:variable“ wurde aktualisiert. Server, die diese Variable verwenden, müssen neu aufgebaut werden, damit die Änderungen wirksam werden.',
            'variable_created' => 'Die neue Variable wurde erfolgreich erstellt und diesem Egg zugewiesen.',
        ],
    ],
];
