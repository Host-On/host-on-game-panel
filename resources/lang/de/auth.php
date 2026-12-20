<?php

return [
    'sign_in' => 'Anmelden',
    'go_to_login' => 'Zur Anmeldung',
    'failed' => 'Es wurde kein Konto mit diesen Zugangsdaten gefunden.',

    'forgot_password' => [
        'label' => 'Passwort vergessen?',
        'label_help' => 'Gib die E-Mail-Adresse deines Kontos ein, um Anweisungen zum Zurücksetzen deines Passworts zu erhalten.',
        'button' => 'Konto wiederherstellen',
    ],

    'reset_password' => [
        'button' => 'Zurücksetzen und anmelden',
    ],

    'two_factor' => [
        'label' => 'Zwei-Faktor-Token',
        'label_help' => 'Dieses Konto erfordert eine zweite Authentifizierungsebene, um fortzufahren. Bitte gib den von deinem Gerät erzeugten Code ein, um die Anmeldung abzuschließen.',
        'checkpoint_failed' => 'Der Zwei-Faktor-Authentifizierungs-Token war ungültig.',
    ],

    'throttle' => 'Zu viele Anmeldeversuche. Bitte versuche es in :seconds Sekunden erneut.',
    'password_requirements' => 'Das Passwort muss mindestens 8 Zeichen lang sein und sollte nur für diese Seite verwendet werden.',
    '2fa_must_be_enabled' => 'Der Administrator hat festgelegt, dass für dein Konto die Zwei-Faktor-Authentifizierung aktiviert sein muss, um das Panel zu verwenden.',

    // Kundenfreundliche Titel und Beschriftungen für Anmeldung und Passwort-Flow.
    'welcome_back' => 'Willkommen zurück',
    'sign_in_subtitle' => 'Melde dich bei deinem Host-On.Games Panel an',
    'username_or_email' => 'Benutzername oder E-Mail',
    'password' => 'Passwort',
    'device_checkpoint' => 'Geräteprüfung',
    'verify_identity_subtitle' => 'Bestätige deine Identität, um fortzufahren',
    'recovery_code' => 'Wiederherstellungscode',
    'authentication_code' => 'Authentifizierungscode',
    'recovery_code_help' => 'Gib einen der Wiederherstellungscodes ein, die bei der Einrichtung der Zwei-Faktor-Authentifizierung für dieses Konto erstellt wurden, um fortzufahren.',
    'two_factor_code_help' => 'Gib den von deinem Gerät erzeugten Zwei-Faktor-Token ein.',
    'continue' => 'Fortfahren',
    'lost_my_device' => 'Ich habe mein Gerät verloren',
    'have_my_device' => 'Ich habe mein Gerät',
    'return_to_login' => 'Zurück zur Anmeldung',
    'request_password_reset' => 'Passwort zurücksetzen',
    'request_password_reset_subtitle' => 'Wir senden dir einen Reset-Link per E-Mail',
    'send_email' => 'E-Mail senden',
    'reset_password_title' => 'Passwort zurücksetzen',
    'reset_password_subtitle' => 'Wähle ein neues Passwort',
    'new_password' => 'Neues Passwort',
    'confirm_new_password' => 'Neues Passwort bestätigen',
    'password_length_help' => 'Passwörter müssen mindestens 8 Zeichen lang sein.',
    'email' => 'E-Mail',
    'error' => 'Fehler',
    'success' => 'Erfolgreich',

    // Clientseitige Validierungsmeldungen.
    'validation' => [
        'username_required' => 'Bitte gib einen Benutzernamen oder eine E-Mail-Adresse ein.',
        'password_required' => 'Bitte gib das Passwort deines Kontos ein.',
        'email_required' => 'Bitte gib eine gültige E-Mail-Adresse ein, um fortzufahren.',
        'new_password_required' => 'Ein neues Passwort ist erforderlich.',
        'new_password_min' => 'Dein neues Passwort sollte mindestens 8 Zeichen lang sein.',
        'password_confirmation_required' => 'Dein neues Passwort stimmt nicht überein.',
        'password_confirmation_match' => 'Dein neues Passwort stimmt nicht überein.',
    ],
];
