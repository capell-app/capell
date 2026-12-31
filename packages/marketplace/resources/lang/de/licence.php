<?php

declare(strict_types=1);

return [
    'notice' => [
        'reassurance' => 'Ihre Website funktioniert weiter, während Sie dies klären. Lokale und Staging-Websites benötigen nie eine Lizenz.',
        'missing_key' => [
            'heading' => 'Lizenzschlüssel hinzufügen',
            'body' => 'Diese Website verwendet kostenpflichtige Pakete (:packages). Kopieren Sie den Lizenzschlüssel aus Ihrem Capell-Konto und tragen Sie ihn als CAPELL_LICENCE_KEY ein.',
        ],
        'over_limit' => [
            'heading' => 'Ihre Lizenz hat keinen freien Website-Platz',
            'body' => 'Alle :limit Websites dieser Lizenz sind belegt. Geben Sie eine in Ihrem Capell-Konto frei oder wechseln Sie zur unbegrenzten Lizenz.',
        ],
        'expired' => [
            'heading' => 'Ihre Lizenz ist abgelaufen',
            'body' => 'Verlängern Sie sie in Ihrem Capell-Konto, um weiter Aktualisierungen und Support für :packages zu erhalten.',
        ],
        'unlicensed' => [
            'heading' => 'Einige Pakete benötigen eine Lizenz',
            'body' => 'Kein Lizenzschlüssel auf dieser Website deckt :packages ab. Tragen Sie den Schlüssel aus Ihrem Capell-Konto als CAPELL_LICENCE_KEY ein.',
        ],
    ],
    'command' => [
        'no_paid_packages' => 'Es sind keine kostenpflichtigen Pakete installiert. Es gab also nichts zu prüfen, und es wurde nichts gesendet.',
        'state' => 'Lizenzprüfung abgeschlossen: :state.',
    ],
    'dashboard' => [
        'active' => 'Lizenz für diese Website aktiv',
    ],
];
