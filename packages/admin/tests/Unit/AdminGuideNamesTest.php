<?php

declare(strict_types=1);

use Capell\Core\Models\Concerns\HasSitePermissions;

it('names the buttons and fields of the admin as the admin shows them', function (string $guide, array $names): void {
    $contents = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $guide);

    foreach ($names as $name) {
        expect($contents)->toContain('**' . $name . '**');
    }
})->with([
    'adding a language' => fn (): array => ['packages/admin/docs/adding-a-language-to-a-live-site.md', [
        __('capell-admin::form.language_availability'),
        __('capell-admin::form.language_site_setup'),
        __('capell-admin::form.language_setup'),
    ]],
    'several languages' => fn (): array => ['packages/admin/docs/admin-multi-language.md', [
        __('capell-admin::form.language_availability'),
        __('capell-admin::form.language_site_setup'),
        __('capell-admin::form.language_setup'),
    ]],
    'permissions' => fn (): array => ['packages/admin/docs/permissions-and-approval.md', [
        __('capell-admin::button.manage_site_permissions'),
    ]],
    'upgrades' => fn (): array => ['docs/platform/upgrade-operations.md', [
        __('capell-admin::generic.update_everything'),
    ]],
]);

it('names only role methods that a user model has', function (): void {
    preg_match_all('/`(\w*Role\w*Site)(?:\(|`)/', (string) file_get_contents(dirname(__DIR__, 2) . '/docs/permissions-and-approval.md'), $methods);

    expect($methods[1])->not->toBeEmpty();

    foreach ($methods[1] as $method) {
        expect(method_exists(HasSitePermissions::class, $method))->toBeTrue($method);
    }
});
