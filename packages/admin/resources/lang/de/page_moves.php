<?php

declare(strict_types=1);

return [
    'batch' => 'die ausgewählte Gruppe',
    'failed_rollback' => 'Von dieser Auswahl wurde nichts geändert.',
    'target_help' => 'Nur gültige übergeordnete Seiten werden aufgelistet. Seiten anderer Websites oder solche, die Sie nicht bearbeiten dürfen, werden übersprungen.',
    'skipped' => ':page wurde übersprungen: :reason.',
    'moved' => ':page wurde unter :parent verschoben.',
    'reasons' => [
        'unavailable' => 'das Verschieben ist nicht mehr möglich',
        'cross_sites' => 'die übergeordnete Seite gehört zu einer anderen Website',
        'cycle' => 'die übergeordnete Seite ist diese Seite selbst oder eine ihrer Unterseiten',
        'unauthorized' => 'Sie dürfen diese Seite nicht ändern',
        'target_parent_denied' => 'Sie dürfen die gewählte übergeordnete Seite nicht ändern',
        'needs_review' => 'Besucher sehen diese Seite, und das Verschieben ändert ihre Webadressen, was geprüft werden muss',
    ],
];
