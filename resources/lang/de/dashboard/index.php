<?php

return [
    'search' => 'Nach Servern suchen...',
    'no_matches' => 'Es wurden keine Server gefunden, die den Suchkriterien entsprechen.',
    'cpu_title' => 'CPU',
    'memory_title' => 'Arbeitsspeicher',

    // Spiele-Katalog (GamesContainer).
    'games' => [
        'title' => 'Spiele',
        'heading' => 'Wähle dein Spiel',
        'description' => 'Jeder Gameserver läuft auf seiner eigenen isolierten, dedizierten virtuellen Maschine.',
        'coming_soon' => 'Demnächst verfügbar',
        'order' => 'Bestellen',
        'ordering' => '…',
        'back_to_dashboard' => 'Zurück zum Dashboard',
        'badge_cloud' => 'Game Cloud',
        'badge_shared' => 'Auf deiner Cloud',
        'profile_cloud' => '{{cpu}} vCPU · {{memory}} GB RAM · {{disk}} GB NVMe — deine eigene VM',
        'profile_shared' => '{{memory}} GB auf deiner Game Cloud',
        'profile_default' => '{{cpu}} vCPU · {{memory}} GB RAM · {{disk}} GB NVMe',
    ],

    // „Meine Dienste“-Seite (hoston/*).
    'services' => [
        'title' => 'Meine Dienste',
        'description' => 'Deine Game Clouds und Gameserver auf einen Blick.',
        'empty' => 'Du hast noch keine Dienste. <0>Bestelle ein Spiel</0>, um loszulegen.',
        'game_clouds' => 'Game Clouds',
        'games' => 'Spiele',
        'order_another' => 'Weiteres Spiel bestellen',
        'open_server' => 'Server öffnen →',
        'vm_status' => 'VM {{status}}',
        'delete_game' => 'Spiel löschen',
        'delete_game_confirm' => 'Diesen Gameserver entfernen? Die Spieldaten werden gelöscht.',
        'delete_cloud' => 'Cloud löschen',
        'delete_cloud_confirm' => 'Die Game-Cloud-VM löschen? Das kann nicht rückgängig gemacht werden.',
        'delete_cloud_blocked' => 'Zuerst die installierten Spiele entfernen',
    ],

    // Hinweis oberhalb der Serverliste (ProvisioningNotice).
    'notice' => [
        'provisioning_one' => '{{count}} Dienst wird gerade bereitgestellt',
        'provisioning_other' => '{{count}} Dienste werden gerade bereitgestellt',
        'failed_one' => '{{count}} Dienst konnte nicht bereitgestellt werden',
        'failed_other' => '{{count}} Dienste konnten nicht bereitgestellt werden',
        'view_services' => 'Meine Dienste →',
    ],

    // Provisioning-Schritte (ProvisioningProgress).
    'steps' => [
        'preparing' => 'Bereitstellung wird vorbereitet',
        'selecting_host' => 'Host wird ausgewählt',
        'creating_vm' => 'Virtuelle Maschine wird erstellt',
        'configuring_vm' => 'Virtuelle Maschine wird konfiguriert',
        'starting_vm' => 'Virtuelle Maschine wird gestartet',
        'waiting_for_vm' => 'Warten auf virtuelle Maschine',
        'bootstrapping' => 'System wird initialisiert',
        'installing_wings' => 'Wings wird installiert',
        'registering_node' => 'Node wird registriert',
        'configuring_network' => 'Netzwerk wird konfiguriert',
        'creating_allocations' => 'Zuweisungen werden erstellt',
        'creating_game_server' => 'Gameserver wird erstellt',
        'installing_game' => 'Spiel wird installiert',
        'starting_game' => 'Gameserver wird gestartet',
        'verifying' => 'Installation wird geprüft',
    ],

    // Statusbezeichnungen (StatusBadge).
    'status' => [
        'pending' => 'Ausstehend',
        'provisioning' => 'Wird bereitgestellt',
        'terminating' => 'Wird beendet',
        'active' => 'Aktiv',
        'running' => 'Läuft',
        'success' => 'Erfolgreich',
        'failed' => 'Fehlgeschlagen',
        'suspended' => 'Gesperrt',
        'stopped' => 'Gestoppt',
        'terminated' => 'Beendet',
        'completed' => 'Abgeschlossen',
        'rolled_back' => 'Zurückgerollt',
        'waiting_for_bootstrap' => 'Wartet auf Systemstart',
        'rolling_back' => 'Wird zurückgerollt',
    ],

    // Reiter der Unternavigation (routers/routes.ts).
    'tabs' => [
        'account' => 'Konto',
        'api_credentials' => 'API-Zugangsdaten',
        'ssh_keys' => 'SSH-Schlüssel',
        'activity' => 'Aktivität',
        'console' => 'Konsole',
        'files' => 'Dateien',
        'databases' => 'Datenbanken',
        'schedules' => 'Zeitpläne',
        'users' => 'Benutzer',
        'backups' => 'Backups',
        'network' => 'Netzwerk',
        'startup' => 'Start',
        'settings' => 'Einstellungen',
    ],

    // Serverliste (DashboardContainer).
    'servers' => [
        'title' => 'Dashboard',
        'showing_your_servers' => 'Deine Server werden angezeigt',
        'showing_others_servers' => 'Server anderer werden angezeigt',
        'empty_own' => 'Mit deinem Konto sind keine Server verknüpft.',
        'empty_others' => 'Es gibt keine weiteren Server anzuzeigen.',
    ],

    // Serverzeilen-Zustände (ServerRow).
    'row' => [
        'suspended' => 'Gesperrt',
        'connection_error' => 'Verbindungsfehler',
        'under_maintenance' => 'Wartungsarbeiten',
        'transferring' => 'Wird übertragen',
        'installing' => 'Wird installiert',
        'restoring_backup' => 'Backup wird wiederhergestellt',
        'unavailable' => 'Nicht verfügbar',
        'unlimited' => 'Unbegrenzt',
        'of' => 'von {{limit}}',
    ],

    // Serversuche (SearchContainer, SearchModal).
    'search_tooltip' => 'Suche',
    'search_label' => 'Suchbegriff',
    'search_description' => 'Gib einen Servernamen, eine UUID oder eine Zuweisung ein, um die Suche zu starten.',
    'search_validation' => 'Bitte gib mindestens drei Zeichen ein, um die Suche zu starten.',
];
