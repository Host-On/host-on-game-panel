<?php

return [
    'validation' => [
        'fqdn_not_resolvable' => 'Der angegebene FQDN oder die IP-Adresse löst nicht zu einer gültigen IP-Adresse auf.',
        'fqdn_required_for_ssl' => 'Für die Verwendung von SSL auf diesem Node ist ein vollständig qualifizierter Domänenname (FQDN) erforderlich, der zu einer öffentlichen IP-Adresse aufgelöst wird.',
    ],
    'notices' => [
        'allocations_added' => 'Die Zuweisungen wurden erfolgreich zu diesem Node hinzugefügt.',
        'node_deleted' => 'Der Node wurde erfolgreich aus dem Panel entfernt.',
        'location_required' => 'Es muss mindestens ein Standort konfiguriert sein, bevor diesem Panel ein Node hinzugefügt werden kann.',
        'node_created' => 'Der neue Node wurde erfolgreich erstellt. Der Daemon auf dieser Maschine kann automatisch konfiguriert werden, indem der Tab „Konfiguration“ aufgerufen wird. Bevor Server hinzugefügt werden können, muss zuerst mindestens eine IP-Adresse und ein Port zugewiesen werden.',
        'node_updated' => 'Die Node-Informationen wurden aktualisiert. Falls Daemon-Einstellungen geändert wurden, muss der Daemon neu gestartet werden, damit diese wirksam werden.',
        'unallocated_deleted' => 'Alle nicht zugewiesenen Ports für <code>:ip</code> wurden gelöscht.',
    ],
];
