<?php

declare(strict_types=1);

use Capell\Core\Enums\CacheEnum;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Lookup\ArrayCache;

it('works out again the answers of the named cache groups, and keeps the others', function (): void {
    $answers = fn (string $answer): array => array_map(
        fn (CacheEnum $group): mixed => resolve(ArrayCache::class)->remember($group->value . '-example', fn (): string => $answer),
        [CacheEnum::HasFoundationTheme, CacheEnum::Site, CacheEnum::RelationExists],
    );

    expect($answers('old'))->toBe(['old', 'old', 'old'])
        ->and($answers('new'))->toBe(['old', 'old', 'old']);

    CapellCoreHelper::flushCache([CacheEnum::HasFoundationTheme, CacheEnum::Site]);

    expect($answers('new'))->toBe(['new', 'new', 'old']);
});
