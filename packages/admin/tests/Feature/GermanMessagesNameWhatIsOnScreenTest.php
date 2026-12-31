<?php

declare(strict_types=1);

it('names a button in a German message as the button is called', function (string $message, string $button): void {
    app()->setLocale('de');

    expect(__($message))->toContain('„' . __($button) . '“');
})->with([
    'languages of the site' => ['capell-admin::message.page_site_unsupported_languages', 'capell-admin::button.use_site_languages'],
    'more extensions' => ['capell-admin::generic.marketplace_setup_guide_after', 'capell-admin::button.get_more_extensions'],
]);
