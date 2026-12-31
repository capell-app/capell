<?php

declare(strict_types=1);

use Capell\Marketplace\Enums\ExtensionKind;

it('labels marketplace extension kinds', function (): void {
    expect(ExtensionKind::Theme->getLabel())->toBe('Theme')
        ->and(ExtensionKind::Widget->getLabel())->toBe('Widget')
        ->and(ExtensionKind::Integration->getLabel())->toBe('Integration')
        ->and(ExtensionKind::Field->getLabel())->toBe('Field')
        ->and(ExtensionKind::Block->getLabel())->toBe('Block')
        ->and(ExtensionKind::Tool->getLabel())->toBe('Tool');
});

it('names the kinds of extensions in the language of the person', function (): void {
    app()->setLocale('de');

    expect(ExtensionKind::Field->getLabel())->toBe('Feld')
        ->and(ExtensionKind::Tool->getLabel())->toBe('Werkzeug');
});
