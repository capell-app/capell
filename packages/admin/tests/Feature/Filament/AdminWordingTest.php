<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\PageUrls\PageUrlResource;

it('names page URLs with the acronym in capitals', function (): void {
    expect(PageUrlResource::getTitleCaseModelLabel())->toBe('Page URL')
        ->and(PageUrlResource::getTitleCasePluralModelLabel())->toBe('Page URLs');
});

it('keeps admin labels specific to what they act on', function (string $actual, string $expected): void {
    expect($actual)->toBe($expected);
})->with([
    'the blueprint action shared by sites and media' => [fn (): string => __('capell-admin::button.edit_blueprint'), 'Edit blueprint'],
    'the redirect origin column beside the source path' => [fn (): string => __('capell-admin::table.is_manual'), 'Origin'],
    'the command palette, which only searches commands' => [fn (): string => __('capell-admin::palette.search_placeholder'), 'Search commands…'],
]);
