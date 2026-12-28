<?php

declare(strict_types=1);

return [
    'static_page_response_failed' => ':url: HTTP :status received; expected a successful HTML response.',
    'static_page_url_unmatched' => ':url: no eligible published page URL matched the explicit export request.',
    'static_generation_incomplete' => "Static generation failed. No new manifest was published. Fix these pages and retry:\n:failures",
    'static_artifact_write_failed' => 'Could not publish static artifact [:path]. Check directory permissions and available disk space, then retry.',
    'static_livewire_version_changed' => 'Regenerate static exports for this Livewire version: run php artisan capell:generate-html without site or URL filters from the current release, then replace any externally hosted export before publishing.',
    'frontend_migration_publish_failed' => 'Frontend migration publishing failed.',
    'frontend_schema_migrations_failed' => 'Frontend schema migrations failed.',
    'frontend_settings_migrations_failed' => 'Frontend settings migrations failed.',
    'of' => 'of',
    'pagination_info' => 'Showing :from to :to of :total results',
    'past_last_page' => 'This list has no page :page, so please start again on :link.',
    'first_page_link' => 'the first page',
    'result_found' => 'result',
    'results_found' => 'results',
    'result_range' => ':from to :to',
    'showing' => 'Showing',
    'consent_frame_waiting' => 'This embedded content loads once you allow the cookies it needs.',
    'consent_frame_manage' => 'Choose cookie settings',
    'livewire_stale_snapshot_reload' => "This page could not be updated, possibly because it is out of date.\nWould you like to refresh the page?",
];
