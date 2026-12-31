<?php

declare(strict_types=1);

return [
    'title' => 'Server unter Last',
    'description' => 'Ein Server ist seit mehreren Minuten durchgehend ausgelastet. Seiten werden weiterhin geladen, aber geplante Aufgaben und die Verwaltung können langsamer werden.',
    'node' => ':node: :status',
    'open_site_health' => 'Öffnen Sie den Website-Zustand, um die Messwerte zu sehen',
    'section' => 'Serverlast',
    'section_empty' => 'Noch keine Messwerte vom Server. Sobald der Scheduler läuft, zeichnet er jede Minute einen auf.',
    'section_detail' => 'Last :load auf :cores Kernen, :tasks geplante Aufgaben starteten beim letzten Lauf :processes PHP-Prozesse.',
    'busiest_detail' => 'Aktivste Prozesse: :processes.',
    'slowest_detail' => 'Langsamste geplante Aufgaben: :tasks.',
    'trend_day' => 'Letzte 24 Stunden: Last im Schnitt :average, Spitze :peak der Kapazität gegen :peak_at.',
    'trend_week' => 'Letzte 7 Tage: Last im Schnitt :average, Spitze :peak der Kapazität gegen :peak_at. Stärkste Stunden: :from bis :to.',
    'trend_week_short' => 'Letzte 7 Tage: Last im Schnitt :average, Spitze :peak der Kapazität gegen :peak_at.',
    'trend_none' => 'Trends erscheinen hier, wenn der Server einige Stunden lang gemessen wurde.',
    'trend_busiest_tasks' => 'Längste geplante Aufgaben dieser Woche: :tasks.',
    'guidance_peak_critical' => 'Die Last überstieg, was die Kerne leisten können (:peak der Kapazität). Verlegen Sie aufwendige geplante Aufgaben aus den stärksten Stunden oder ergänzen Sie Kerne.',
    'guidance_peak_warning' => 'Die Last kam in der Spitze nahe an die Kapazitätsgrenze (:peak). Legen Sie neue geplante Aufgaben nicht in die stärksten Stunden.',
    'guidance_memory' => 'Der verfügbare Arbeitsspeicher sank diese Woche auf :percent %. Verringern Sie die Zahl der PHP-Worker oder ergänzen Sie Speicher, bevor der Server Swap nutzt.',
    'guidance_swap' => 'Der Server nutzte diese Woche bis zu :percent % seines Swaps. Swap ist langsam: Ergänzen Sie Speicher oder verringern Sie die Zahl der PHP-Worker.',
    'guidance_queue' => 'Bis zu :jobs Jobs warteten in der Warteschlange. Ergänzen Sie einen Queue-Worker, wenn Jobs jeden Tag so lange warten.',
    'guidance_room' => 'Die Last blieb diese Woche unter :ceiling der Kapazität, es ist also Platz für weitere geplante Aufgaben.',
    'remediation' => 'Jeder geplante Befehl startet einen eigenen PHP-Prozess und bootet die gesamte Anwendung. Führen Sie aufwendige Aufgaben seltener oder im Scheduler-Prozess aus und prüfen Sie die Messwerte nach zehn Minuten erneut.',
];
