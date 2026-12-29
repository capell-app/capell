<?php

declare(strict_types=1);

use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Exceptions\ConfiguratorTypeNotFoundException;

it('includes key target and resource in missing type messages', function (): void {
    $exception = ConfiguratorTypeNotFoundException::forKey(
        'landing-page',
        ConfiguratorTypeEnum::Page,
        'default',
    );

    expect($exception->getMessage())
        ->toContain('landing-page', 'Page', '`default`');
});

it('includes target and resource in missing default messages', function (): void {
    $exception = ConfiguratorTypeNotFoundException::forDefault(
        ConfiguratorTypeEnum::Page,
        'default',
    );

    expect($exception->getMessage())
        ->toContain('Page', '`default`');
});
