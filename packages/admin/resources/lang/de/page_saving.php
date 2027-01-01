<?php

declare(strict_types=1);

return [
    // The buttons, the same in every editor of a page.
    'save' => 'Speichern',
    'publish' => 'Veröffentlichen',
    'save_draft' => 'Entwurf speichern',
    'send_for_review' => 'Zur Prüfung senden',
    'save_as_draft' => 'Als Entwurf speichern',
    'schedule' => 'Zeitpunkt planen',
    'unpublish' => 'Offline nehmen',
    'save_to' => 'In :name speichern',

    // Asked by Save while a workspace is open.
    'save_live_title' => 'Die Seite online ändern?',
    'save_to_instead' => 'Besucher sehen das sofort. Lieber in :name speichern?',
    'workspace_not_open' => 'Der Arbeitsbereich ist nicht mehr offen, deshalb wurde nichts gespeichert. Ihre Änderungen stehen noch im Formular.',

    // The badge beside the name.
    'standing_live' => 'Online',
    'standing_draft' => 'Entwurf',
    'standing_scheduled' => 'Geplant',
    'standing_not_live' => 'Nicht online',

    // The line above the form.
    'waiting' => 'Sie haben Änderungen, die noch nicht online sind',
    'goes_live' => 'Geht online: :date',
    'overdue' => 'Sollte online gehen: :date. Das ist nicht geschehen',
    'comes_down' => 'Geht offline: :date',
    'draft_by' => 'Entwurf von :name, :time',
    'someone' => 'jemandem',
    'discard' => 'Verwerfen',
    'see_live' => 'Seite ansehen, wie sie online ist',
    'change' => 'Ändern',
    'cancel' => 'Aufheben',
    'today_at' => 'heute :time',
    'yesterday_at' => 'gestern :time',
    'date_at' => ':date, :time',
    'date_format' => 'j. F',
    'date_format_year' => 'j. F Y',

    // Schedule.
    'goes_live_on' => 'Geht online am',
    'comes_down_on' => 'Geht offline am',
    'optional' => 'Sie können dieses Feld leer lassen.',
    'comes_down_first' => 'Wählen Sie einen Zeitpunkt, nachdem die Seite online geht.',
    'choose_a_date' => 'Wählen Sie mindestens ein Datum.',
    'cancel_schedule_title' => 'Diese Termine aufheben?',
    'cancel_schedule_body' => 'Die Seite bleibt, wie sie jetzt ist, bis Sie sie veröffentlichen oder offline nehmen.',
    'scheduled' => 'Die Termine sind gesetzt',
    'change_schedule' => 'Termine ändern',
    'cancel_schedule' => 'Termine aufheben',
    'schedule_cancelled' => 'Die Termine sind aufgehoben',
    'live_changed_before_schedule' => 'Die Seite wurde online geändert, nachdem dieser Entwurf begonnen wurde: :changes. Veröffentlichen Sie den Entwurf selbst, damit Sie sehen, was er ersetzt.',
    'scheduler_stopped' => 'Diese Website hat ihre zeitgesteuerten Aufgaben zuletzt nicht ausgeführt. Der Entwurf geht deshalb vielleicht nicht von selbst online. Bitten Sie die Person, die die Website betreut, das zu prüfen.',

    // What a save, a discard or a date did.
    'saved_live' => 'Gespeichert. Besucher sehen Ihre Änderungen jetzt.',
    'draft_saved' => 'Entwurf gespeichert. Besucher sehen ihn nicht.',
    'dated_draft_saved' => 'Entwurf gespeichert. Er geht online: :date.',
    'unpublish_body' => 'Besucher sehen diese Seite dann nicht mehr.',
    'discard_title' => 'Entwurf verwerfen?',
    'discard_body' => 'Der Entwurf wird für alle gelöscht. Die Seite bleibt online, wie sie ist.',
    'discard_body_not_live' => 'Der Entwurf wird für alle gelöscht. Die Seite ist wieder so, wie sie zuletzt gespeichert wurde.',
    'discarded' => 'Der Entwurf wurde verworfen',
    'draft_not_shown' => 'Dieses Formular kann den Entwurf dieser Seite nicht anzeigen, deshalb wurde nichts gespeichert. Verwerfen Sie zuerst den Entwurf.',

    // Unsaved work.
    'unsaved' => 'Sie haben nicht gespeicherte Arbeit von :time',
    'restore' => 'Weiterarbeiten',
    'restore_body' => 'Sie ersetzen, was jetzt im Formular steht.',
    'unsaved_discard_body' => 'Sie werden gelöscht. Das lässt sich nicht rückgängig machen.',
    'saved_since' => ':name hat seitdem gespeichert. Wenn Sie weiterarbeiten, ersetzt Ihr nächstes Speichern das.',
    'saved_since_own' => 'Sie haben seitdem gespeichert. Wenn Sie weiterarbeiten, ersetzt Ihr nächstes Speichern das.',
    'replace_newer_title' => 'Ersetzen, was :name gespeichert hat?',
    'replace_newer_body' => ':name hat diese Seite gespeichert, seit Sie Ihren Text geschrieben haben. Beim Speichern tritt Ihr Text an diese Stelle. Der Verlauf der Seite behält die andere Fassung.',
    'replace_newer' => 'Meinen Text speichern',
    'kept' => 'Für Sie behalten um :time. Besucher sehen das noch nicht.',
    'not_kept' => 'Noch nicht behalten. Ihr Text steht noch in diesem Fenster, lassen Sie es also offen.',
    'not_kept_too_large' => 'Nicht behalten: Die Seite ist zu groß. Speichern Sie selbst, bevor Sie gehen.',

    // A draft that was to go live by itself.
    'schedule_stopped_title' => '„:page“ geht nicht mehr von selbst online',
    'schedule_stopped_edited' => ':name hat den Entwurf geändert und darf ihn nicht veröffentlichen. Sehen Sie ihn an und wählen Sie einen neuen Zeitpunkt, oder veröffentlichen Sie ihn.',
    'schedule_stopped_failed' => 'Der Entwurf ging nicht wie geplant online. Die Seite ist online, wie sie war, und der Entwurf bleibt erhalten. :reason',
    'schedule_not_live' => 'Die Seite war nicht mehr online.',
    'schedule_nobody' => 'Die Person, die den Zeitpunkt gewählt hat, darf sie nicht mehr veröffentlichen.',
    'schedule_in_bin' => 'Die Seite war im Papierkorb.',
    'schedule_problem' => 'Etwas ist schiefgegangen. Öffnen Sie den Entwurf und veröffentlichen Sie ihn.',
    'open_page' => 'Seite öffnen',
];
