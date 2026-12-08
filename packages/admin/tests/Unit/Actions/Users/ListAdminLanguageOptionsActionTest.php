<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\ListAdminLanguageOptionsAction;
use Capell\Core\Models\Language;

it('returns enabled languages the admin has translations for, ordered for admin language selection', function (): void {
    $german = Language::factory()->forCountry('Deutsch', 'de_DE', 'de', 'de', order: 2)->create(['status' => true]);
    $english = Language::factory()->english(order: 1)->create(['status' => true]);

    // No admin translations ship for Welsh, so choosing it would change nothing.
    Language::factory()->forCountry('Cymraeg', 'cy', 'cy', 'gb-wls', order: 3)->create(['status' => true]);
    Language::factory()->french(order: 4)->create(['status' => false]);

    expect(ListAdminLanguageOptionsAction::run()->all())->toBe([
        $english->getKey() => 'English',
        $german->getKey() => 'Deutsch',
    ]);
});
