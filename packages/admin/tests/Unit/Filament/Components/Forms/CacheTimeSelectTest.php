<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\CacheTimeSelect;

it('labels the page cache setting as caching, not as a sitemap setting', function (): void {
    $field = CacheTimeSelect::make('meta.cache_time');

    expect($field->getLabel())->toBe('Page cache time');
});
