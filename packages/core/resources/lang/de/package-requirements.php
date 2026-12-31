<?php

declare(strict_types=1);

return [
    'not_enabled' => 'Paket [:package] benötigt [:requirement]. Diese Voraussetzung ist nicht installiert bzw. aktiviert oder wird durch eine andere unerfüllte Voraussetzung blockiert. Um sie hinzuzufügen, führen Sie aus: php artisan capell:extension-install :requirement',
    'source_missing' => 'Paket [:package] benötigt [:requirement], dessen Quelle nicht verfügbar ist. Stellen Sie die Voraussetzung über Composer bereit, installieren und aktivieren Sie sie und wiederholen Sie dann das Upgrade.',
    'manual_required' => 'Paket [:package] benötigt [:requirement]. Diese Voraussetzung ist nicht aktiviert. Die automatische Reparatur braucht ein nicht interaktives Upgrade und ein verfügbares Capell-eigenes Paket mit intaktem Lebenszyklus und gültiger Laufzeitberechtigung. Um es selbst hinzuzufügen, führen Sie aus: php artisan capell:extension-install :requirement. Beheben Sie genannte Fehler bei Lebenszyklus oder Berechtigung und versuchen Sie es erneut.',
    'circular' => 'Paket [:package] hat eine zirkuläre Abhängigkeit bei der Voraussetzung [:requirement]. Korrigieren Sie vor dem Upgrade die Voraussetzungen im Manifest.',
    'upgrade_failed' => 'Die Voraussetzung [:requirement] für Paket [:package] konnte nicht installiert oder aktiviert werden: :reason',
    'upgrade_repaired' => 'Voraussetzung [:requirement] für Paket [:package] installiert und aktiviert.',
    'upgrade_dry_run' => 'Paket [:package] benötigt [:requirement]. Diese Voraussetzung würde bei einem nicht interaktiven Upgrade installiert oder aktiviert.',
    'runtime_skipped' => 'Laufzeit des installierten Pakets [:package] wird übersprungen: Das benötigte Paket [:requirement] ist nicht installiert bzw. aktiviert, oder seine Laufzeit wird durch eine andere Voraussetzung blockiert.',
    'diagnostic_failed' => 'Installierte Laufzeit wird durch unerfüllte Paketvoraussetzungen blockiert: :requirements.',
    'diagnostic_skipped' => 'Übersprungene Pakete, deren Laufzeit erst startet, wenn ihre Voraussetzungen aktiviert sind: :packages.',
    'diagnostic_remediation' => 'Installieren und aktivieren Sie jede genannte Voraussetzung, oder führen Sie php artisan capell:upgrade --force --no-interaction aus, um verfügbare Capell-eigene Voraussetzungen abzugleichen. Versuchen Sie es in einer neu gestarteten Anwendung erneut und laden Sie dauerhaft laufende Worker neu.',
];
