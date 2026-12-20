<?php

return [
    'exceptions' => [
        'no_new_default_allocation' => 'Es wird versucht, die Standard-Zuweisung dieses Servers zu löschen, allerdings ist keine Ausweich-Zuweisung vorhanden.',
        'marked_as_failed' => 'Dieser Server wurde als fehlgeschlagene Installation markiert. Der aktuelle Status kann in diesem Zustand nicht umgeschaltet werden.',
        'skipping_install_script' => 'Dieser Server ist so konfiguriert, dass das Installationsskript seines Eggs übersprungen wird. Eine Neuinstallation ist erst möglich, nachdem diese Einstellung deaktiviert wurde.',
        'bad_variable' => 'Beim Validieren der Variable :name ist ein Fehler aufgetreten.',
        'daemon_exception' => 'Bei der Kommunikation mit dem Daemon ist eine Ausnahme aufgetreten, die zu dem Statuscode HTTP/:code führte. Diese Ausnahme wurde protokolliert. (Anfrage-ID: :request_id)',
        'default_allocation_not_found' => 'Die angeforderte Standard-Zuweisung wurde in den Zuweisungen dieses Servers nicht gefunden.',
    ],
    'alerts' => [
        'startup_changed' => 'Die Startkonfiguration dieses Servers wurde aktualisiert. Falls das Nest oder Egg dieses Servers geändert wurde, wird jetzt eine Neuinstallation durchgeführt.',
        'server_deleted' => 'Der Server wurde erfolgreich aus dem System gelöscht.',
        'server_created' => 'Der Server wurde erfolgreich im Panel erstellt. Dem Daemon bitte einige Minuten Zeit geben, um den Server vollständig zu installieren.',
        'build_updated' => 'Die Build-Details dieses Servers wurden aktualisiert. Einige Änderungen werden erst nach einem Neustart wirksam.',
        'suspension_toggled' => 'Der Sperrstatus des Servers wurde auf :status geändert.',
        'rebuild_on_boot' => 'Dieser Server wurde als „Neuaufbau des Docker-Containers erforderlich“ markiert. Dies geschieht beim nächsten Start des Servers.',
        'install_toggled' => 'Der Installationsstatus dieses Servers wurde umgeschaltet.',
        'server_reinstalled' => 'Dieser Server wurde für eine Neuinstallation in die Warteschlange eingereiht, die jetzt beginnt.',
        'details_updated' => 'Die Serverdetails wurden erfolgreich aktualisiert.',
        'docker_image_updated' => 'Das Standard-Docker-Image für diesen Server wurde erfolgreich geändert. Ein Neustart ist erforderlich, damit diese Änderung wirksam wird.',
        'node_required' => 'Es muss mindestens ein Node konfiguriert sein, bevor diesem Panel ein Server hinzugefügt werden kann.',
        'transfer_nodes_required' => 'Es müssen mindestens zwei Nodes konfiguriert sein, bevor Server übertragen werden können.',
        'transfer_started' => 'Die Server-Übertragung wurde gestartet.',
        'transfer_not_viable' => 'Der ausgewählte Node verfügt nicht über den erforderlichen Festplattenspeicher oder Arbeitsspeicher, um diesen Server aufzunehmen.',
    ],
];
