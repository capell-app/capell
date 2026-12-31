<?php

declare(strict_types=1);

return [
    'list_subheading' => 'Webhook-Zustellungen von Zahlungs-, E-Mail- und anderen Anbietern. Jedes Ereignis wird einmal gespeichert und über die Warteschlange verarbeitet. Spielen Sie es erneut ab, nachdem Sie die Fehlerursache behoben haben.',
    'provider' => 'Anbieter',
    'type' => 'Ereignistyp',
    'subject' => 'Betreff',
    'status' => 'Status',
    'attempts' => 'Versuche',
    'last_error' => 'Letzter Fehler',
    'occurred_at' => 'Vom Anbieter gesendet',
    'processed_at' => 'Verarbeitet',
    'statuses' => [
        'received' => 'Wartend',
        'processing' => 'Wird verarbeitet',
        'processed' => 'Verarbeitet',
        'ignored' => 'Ignoriert',
        'failed' => 'Fehlgeschlagen',
    ],
    'empty_heading' => 'Noch keine Webhook-Ereignisse',
    'replay' => 'Erneut verarbeiten',
    'replay_heading' => 'Dieses Webhook-Ereignis erneut abspielen?',
    'replay_description' => 'Das Ereignis wird erneut für seinen Handler in die Warteschlange gestellt. Handler können gefahrlos wiederholt werden, prüfen Sie aber zuerst, warum es fehlgeschlagen ist.',
    'replay_force' => 'Erneut anwenden',
    'replay_force_help' => 'Dieses Ereignis wurde bereits verarbeitet. Aktivieren Sie dies nur, wenn sein Handler es ein zweites Mal anwenden muss.',
    'replay_outcomes' => [
        'queued' => 'Das Webhook-Ereignis steht erneut für seinen Handler in der Warteschlange.',
        'ignored' => 'Dieses Ereignis wurde ignoriert, weil sein Anbieter diesen Typ nicht verarbeitet. Es gibt also nichts erneut abzuspielen.',
        'already-processed' => 'Dieses Ereignis wurde bereits verarbeitet und deshalb nicht eingereiht. Aktivieren Sie „Erneut anwenden“, um es erneut abzuspielen.',
        'already-queued' => 'Dieses Ereignis wartet bereits oder läuft gerade und wurde deshalb nicht erneut eingereiht. Warten Sie, bis es fertig ist, und prüfen Sie dann seinen Status.',
    ],
];
