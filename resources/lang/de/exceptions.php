<?php

return [
    'daemon_connection_failed' => 'Bei der Kommunikation mit dem Daemon ist eine Ausnahme aufgetreten, die zu dem Statuscode HTTP/:code führte. Diese Ausnahme wurde protokolliert.',
    'node' => [
        'servers_attached' => 'Ein Node kann nur gelöscht werden, wenn keine Server mit ihm verbunden sind.',
        'daemon_off_config_updated' => 'Die Daemon-Konfiguration wurde aktualisiert, allerdings trat beim automatischen Aktualisieren der Konfigurationsdatei auf dem Daemon ein Fehler auf. Die Konfigurationsdatei (config.yml) muss manuell aktualisiert werden, damit der Daemon diese Änderungen übernimmt.',
    ],
    'allocations' => [
        'server_using' => 'Ein Server ist dieser Zuweisung derzeit zugeordnet. Eine Zuweisung kann nur gelöscht werden, wenn ihr derzeit kein Server zugeordnet ist.',
        'too_many_ports' => 'Das Hinzufügen von mehr als 1000 Ports in einem einzelnen Bereich auf einmal wird nicht unterstützt.',
        'invalid_mapping' => 'Das angegebene Mapping für :port war ungültig und konnte nicht verarbeitet werden.',
        'cidr_out_of_range' => 'Die CIDR-Notation erlaubt nur Masken zwischen /25 und /32.',
        'port_out_of_range' => 'Ports einer Zuweisung müssen größer als 1024 und kleiner oder gleich 65535 sein.',
    ],
    'nest' => [
        'delete_has_servers' => 'Ein Nest mit aktiven Servern kann nicht aus dem Panel gelöscht werden.',
        'egg' => [
            'delete_has_servers' => 'Ein Egg mit aktiven Servern kann nicht aus dem Panel gelöscht werden.',
            'invalid_copy_id' => 'Das für das Kopieren eines Skripts ausgewählte Egg existiert entweder nicht oder kopiert selbst ein Skript.',
            'must_be_child' => 'Die Anweisung „Kopiereinstellungen von“ für dieses Egg muss eine untergeordnete Option des ausgewählten Nests sein.',
            'has_children' => 'Dieses Egg ist einem oder mehreren anderen Eggs übergeordnet. Bitte lösche diese Eggs, bevor du dieses Egg löscht.',
        ],
        'variables' => [
            'env_not_unique' => 'Die Umgebungsvariable :name muss für dieses Egg eindeutig sein.',
            'reserved_name' => 'Die Umgebungsvariable :name ist geschützt und kann keiner Variable zugewiesen werden.',
            'bad_validation_rule' => 'Die Validierungsregel „:rule“ ist keine gültige Regel für diese Anwendung.',
        ],
        'importer' => [
            'json_error' => 'Beim Parsen der JSON-Datei ist ein Fehler aufgetreten: :error.',
            'file_error' => 'Die angegebene JSON-Datei war ungültig.',
            'invalid_json_provided' => 'Die angegebene JSON-Datei liegt in einem nicht erkennbaren Format vor.',
        ],
    ],
    'subusers' => [
        'editing_self' => 'Das Bearbeiten des eigenen Unterbenutzer-Kontos ist nicht erlaubt.',
        'user_is_owner' => 'Der Eigentümer des Servers kann nicht als Unterbenutzer für diesen Server hinzugefügt werden.',
        'subuser_exists' => 'Ein Benutzer mit dieser E-Mail-Adresse ist bereits als Unterbenutzer für diesen Server zugewiesen.',
    ],
    'databases' => [
        'delete_has_databases' => 'Ein Datenbank-Hostserver mit aktiven Datenbanken kann nicht gelöscht werden.',
    ],
    'tasks' => [
        'chain_interval_too_long' => 'Das maximale Intervall für eine verkettete Aufgabe beträgt 15 Minuten.',
    ],
    'locations' => [
        'has_nodes' => 'Ein Standort mit aktiven Nodes kann nicht gelöscht werden.',
    ],
    'users' => [
        'node_revocation_failed' => 'Das Widerrufen der Schlüssel auf <a href=":link">Node #:node</a> ist fehlgeschlagen. :error',
    ],
    'deployment' => [
        'no_viable_nodes' => 'Es wurden keine Nodes gefunden, die die angegebenen Anforderungen für die automatische Bereitstellung erfüllen.',
        'no_viable_allocations' => 'Es wurden keine Zuweisungen gefunden, die die Anforderungen für die automatische Bereitstellung erfüllen.',
    ],
    'api' => [
        'resource_not_found' => 'Die angeforderte Ressource existiert auf diesem Server nicht.',
    ],
];
