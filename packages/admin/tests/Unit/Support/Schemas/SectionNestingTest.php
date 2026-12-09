<?php

declare(strict_types=1);

use Capell\Admin\Support\Schemas\SectionNesting;
use Filament\Schemas\Components\Section;

it('treats a section that is not yet placed in a form as sitting outside any card', function (): void {
    $section = Section::make('Loose');

    expect(SectionNesting::sitsInsideCard($section))->toBeFalse();
});
