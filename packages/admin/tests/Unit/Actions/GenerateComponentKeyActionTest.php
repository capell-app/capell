<?php

declare(strict_types=1);

use Capell\Admin\Actions\GenerateComponentKeyAction;

it('generates a deterministic component key', function (): void {
    expect(GenerateComponentKeyAction::run('Title', 1))->toBe('title')
        ->and(GenerateComponentKeyAction::run('Hero Image', 2))->toBe('hero-image-2');
});
