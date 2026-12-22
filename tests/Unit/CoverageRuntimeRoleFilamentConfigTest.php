<?php

declare(strict_types=1);

it('keeps configuration that packages merge while registering', function (): void {
    // Coverage once booted each test's application twice. The second pass rebuilt the
    // configuration without registering providers again, so this value was lost and
    // Filament\Tables\Columns\ImageColumn::getDiskName() threw a TypeError.
    expect(config('filament.default_filesystem_disk'))->toBeString()->not->toBe('');
});
