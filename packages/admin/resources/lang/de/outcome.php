<?php

declare(strict_types=1);

return [
    // What was not done. One group for each thing an action does to a record.
    'deleted' => [
        'not' => '„:name“ wurde nicht gelöscht',
        'not_unnamed' => 'Der Eintrag wurde nicht gelöscht',
        'none' => 'Keiner der :total Einträge wurde gelöscht',
        'some' => ':count von :total gelöscht',
        'done' => 'Gelöscht: :names.',
        'left' => 'Nicht gelöscht: :names.',
    ],
    'deleted_for_good' => [
        'not' => '„:name“ wurde nicht endgültig gelöscht',
        'not_unnamed' => 'Der Eintrag wurde nicht endgültig gelöscht',
        'none' => 'Keiner der :total Einträge wurde endgültig gelöscht',
        'some' => ':count von :total endgültig gelöscht',
        'done' => 'Endgültig gelöscht: :names.',
        'left' => 'Nicht endgültig gelöscht: :names.',
    ],
    'restored' => [
        'not' => '„:name“ wurde nicht wiederhergestellt',
        'not_unnamed' => 'Der Eintrag wurde nicht wiederhergestellt',
        'none' => 'Keiner der :total Einträge wurde wiederhergestellt',
        'some' => ':count von :total wiederhergestellt',
        'done' => 'Wiederhergestellt: :names.',
        'left' => 'Nicht wiederhergestellt: :names.',
    ],
    'copied' => [
        'not' => '„:name“ wurde nicht kopiert',
        'not_unnamed' => 'Der Eintrag wurde nicht kopiert',
        'none' => 'Keiner der :total Einträge wurde kopiert',
        'some' => ':count von :total kopiert',
        'done' => 'Kopiert: :names.',
        'left' => 'Nicht kopiert: :names.',
    ],
    'changed' => [
        'not' => '„:name“ wurde nicht geändert',
        'not_unnamed' => 'Der Eintrag wurde nicht geändert',
        'none' => 'Keiner der :total Einträge wurde geändert',
        'some' => ':count von :total geändert',
        'done' => 'Geändert: :names.',
        'left' => 'Nicht geändert: :names.',
    ],

    'name' => '„:name“',
    'and_more' => '{1}:names und 1 weiterer Eintrag|[2,*]:names und :count weitere Einträge',
    'action_stopped' => '„:action“ wurde nicht abgeschlossen',
    'not_opened' => '„:action“ ließ sich nicht öffnen',
    'not_saved' => 'Nicht gespeichert',
    'not_done' => 'Das hat nicht geklappt',

    'nothing_changed' => 'Es wurde nichts geändert.',
    'maybe_changed' => 'Ein Teil ist vielleicht schon erledigt. Sehen Sie nach, bevor Sie es erneut versuchen.',
    'open_system_health' => 'Systemzustand öffnen',
    'denied_count' => '{1}Bei 1 Eintrag dürfen Sie das nicht. Fragen Sie einen Administrator.|[2,*]Bei :count Einträgen dürfen Sie das nicht. Fragen Sie einen Administrator.',

    // Why, and what to do next.
    'reason' => [
        'fault' => 'In Capell ist etwas schiefgegangen, Kennung :reference. Versuchen Sie es noch einmal. Passiert es wieder, nennen Sie diese Kennung der Person, die Ihre Website betreut.',
        'denied' => 'Dazu fehlt Ihnen das Recht. Fragen Sie einen Administrator.',
        'gone' => 'Der Eintrag ist nicht mehr da. Vielleicht hat ihn jemand anderes gelöscht. Laden Sie die Liste neu.',
        'in_use' => 'Der Eintrag wird noch an anderer Stelle verwendet. Entfernen Sie ihn zuerst dort und versuchen Sie es dann noch einmal.',
        'busy' => 'Jemand anderes hat im selben Moment dasselbe geändert. Warten Sie einige Sekunden und versuchen Sie es dann noch einmal.',
        'unexplained' => 'Eine Regel dieser Website oder einer Erweiterung hat das verhindert und keinen Grund genannt. Fragen Sie die Person, die Ihre Website betreut.',
    ],
];
