<?php

return [
    'location' => [
        'no_location_found' => 'Es wurde kein Datensatz gefunden, der zum angegebenen Kurzcode passt.',
        'ask_short' => 'Kurzcode des Standorts',
        'ask_long' => 'Beschreibung des Standorts',
        'created' => 'Der neue Standort (:name) wurde erfolgreich mit der ID :id erstellt.',
        'deleted' => 'Der angeforderte Standort wurde erfolgreich gelöscht.',
    ],
    'user' => [
        'search_users' => 'Benutzername, Benutzer-ID oder E-Mail-Adresse eingeben',
        'select_search_user' => 'ID des zu löschenden Benutzers (0 eingeben, um erneut zu suchen)',
        'deleted' => 'Der Benutzer wurde erfolgreich aus dem Panel gelöscht.',
        'confirm_delete' => 'Möchtest du diesen Benutzer wirklich aus dem Panel löschen?',
        'no_users_found' => 'Für den angegebenen Suchbegriff wurden keine Benutzer gefunden.',
        'multiple_found' => 'Für den angegebenen Benutzer wurden mehrere Konten gefunden; ein Löschen ist wegen des Flags --no-interaction nicht möglich.',
        'ask_admin' => 'Ist dieser Benutzer ein Administrator?',
        'ask_email' => 'E-Mail-Adresse',
        'ask_username' => 'Benutzername',
        'ask_name_first' => 'Vorname',
        'ask_name_last' => 'Nachname',
        'ask_password' => 'Passwort',
        'ask_password_tip' => 'Um ein Konto mit einem zufällig erzeugten Passwort zu erstellen, das dem Benutzer per E-Mail zugesendet wird, führe diesen Befehl erneut aus (STRG+C) und verwende das Flag `--no-password`.',
        'ask_password_help' => 'Passwörter müssen mindestens 8 Zeichen lang sein und mindestens einen Großbuchstaben sowie eine Zahl enthalten.',
        '2fa_help_text' => [
            'Dieser Befehl deaktiviert die Zwei-Faktor-Authentifizierung für das Konto eines Benutzers, sofern sie aktiviert ist. Verwende diesen Befehl ausschließlich zur Wiederherstellung eines Kontos, wenn der Benutzer ausgesperrt ist.',
            'Falls das nicht beabsichtigt ist, drücke STRG+C, um den Vorgang zu beenden.',
        ],
        '2fa_disabled' => 'Die Zwei-Faktor-Authentifizierung wurde für :email deaktiviert.',
    ],
    'schedule' => [
        'output_line' => 'Job für die erste Aufgabe in `:schedule` (:hash) wird ausgelöst.',
    ],
    'maintenance' => [
        'deleting_service_backup' => 'Die Service-Backup-Datei :file wird gelöscht.',
    ],
    'server' => [
        'rebuild_failed' => 'Die Rebuild-Anfrage für „:name“ (#:id) auf Node „:node“ ist mit folgendem Fehler fehlgeschlagen: :message',
        'reinstall' => [
            'failed' => 'Die Neuinstallations-Anfrage für „:name“ (#:id) auf Node „:node“ ist mit folgendem Fehler fehlgeschlagen: :message',
            'confirm' => 'Eine Neuinstallation für eine Gruppe von Servern ist im Gange. Möchtest du fortfahren?',
        ],
        'power' => [
            'confirm' => 'Die Aktion :action wird gegen :count Server ausgeführt. Möchtest du fortfahren?',
            'action_failed' => 'Die Energie-Aktion für „:name“ (#:id) auf Node „:node“ ist mit folgendem Fehler fehlgeschlagen: :message',
        ],
    ],
    'environment' => [
        'mail' => [
            'ask_smtp_host' => 'SMTP-Host (z. B. smtp.gmail.com)',
            'ask_smtp_port' => 'SMTP-Port',
            'ask_smtp_username' => 'SMTP-Benutzername',
            'ask_smtp_password' => 'SMTP-Passwort',
            'ask_mailgun_domain' => 'Mailgun-Domain',
            'ask_mailgun_endpoint' => 'Mailgun-Endpunkt',
            'ask_mailgun_secret' => 'Mailgun-Secret',
            'ask_mandrill_secret' => 'Mandrill-Secret',
            'ask_postmark_username' => 'Postmark-API-Schlüssel',
            'ask_driver' => 'Welcher Treiber soll zum Senden von E-Mails verwendet werden?',
            'ask_mail_from' => 'E-Mail-Adresse, von der E-Mails stammen sollen',
            'ask_mail_name' => 'Name, der als Absender von E-Mails angezeigt werden soll',
            'ask_encryption' => 'Zu verwendende Verschlüsselungsmethode',
        ],
    ],
];
