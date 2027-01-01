<?php

declare(strict_types=1);

return [
    'edit_this_page' => 'Diese Seite bearbeiten',
    'health' => [
        'beacon_route' => [
            'failed' => 'Die Admin-Beacon-Route ist nicht registriert.',
            'label' => 'Frontend Authoring: Route für den Bearbeitungslink registriert',
            'passed' => 'Die Admin-Beacon-Route ist registriert.',
            'remediation' => 'Stellen Sie sicher, dass FrontendAuthoringServiceProvider die Paketrouten lädt.',
        ],
        'configuration' => [
            'failed' => 'Die Konfiguration capell-frontend-authoring ist nicht geladen.',
            'label' => 'Frontend Authoring: Einstellungen geladen',
            'passed' => 'Das Flag capell-frontend-authoring.enabled ist lesbar.',
            'remediation' => 'Stellen Sie sicher, dass FrontendAuthoringServiceProvider die Paketkonfiguration zusammenführt.',
        ],
        'frontend_hook' => [
            'failed' => [
                'frontend_missing' => 'Das Frontend-Paket ist nicht installiert, daher kann die Schaltfläche „Diese Seite bearbeiten“ nicht zu öffentlichen Seiten hinzugefügt werden.',
                'inline_beacon' => 'Das installierte Frontend-Paket fügt öffentlichen Seiten weiterhin ein eigenes Beacon hinzu, daher ist die Schaltfläche „Diese Seite bearbeiten“ deaktiviert, um zwei Beacons zu vermeiden.',
                'page_data_missing' => 'Das installierte Frontend-Paket enthält keine Seitendaten-Komponente, die geprüft werden könnte, daher ist die Schaltfläche „Diese Seite bearbeiten“ deaktiviert.',
            ],
            'label' => 'Frontend Authoring: Schaltfläche an öffentliche Seiten angefügt',
            'passed' => 'Das installierte Frontend-Paket unterstützt die Schaltfläche „Diese Seite bearbeiten“.',
            'remediation' => 'Aktualisieren Sie Capell Frontend und Frontend Authoring gemeinsam und laden Sie die Anwendung anschließend neu.',
        ],
    ],
];
