<?php

declare(strict_types=1);

use Capell\Admin\Exceptions\FilamentPanelNotRegisteredException;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\Filament\PlainLabel;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\HtmlString;

it('resolves a registered panel and refuses an unknown panel id', function (): void {
    expect(FilamentPanels::get('admin')->getId())->toBe('admin')
        ->and(fn (): Panel => FilamentPanels::get('missing-panel'))
        ->toThrow(FilamentPanelNotRegisteredException::class, 'No Filament panel is registered with the id [missing-panel].');
});

it('refuses to resolve the current panel when none is current', function (): void {
    Filament::setCurrentPanel(null);

    expect(fn (): Panel => FilamentPanels::current())
        ->toThrow(FilamentPanelNotRegisteredException::class, 'No Filament panel is current.');
});

it('turns string and Htmlable labels into plain text', function (): void {
    expect(PlainLabel::from('Pages'))->toBe('Pages')
        ->and(PlainLabel::from(new HtmlString('<span class="label">Media &amp; files</span>')))->toBe('Media &amp; files')
        ->and(PlainLabel::from(null))->toBeNull();
});
