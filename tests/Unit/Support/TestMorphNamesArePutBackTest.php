<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Tests\AbstractTestCase;
use Illuminate\Database\Eloquent\Relations\Relation;

it('takes back the model names a test added', function (): void {
    Relation::morphMap(['left-behind' => Page::class]);

    new ReflectionMethod(AbstractTestCase::class, 'restoreMorphMap')->invoke($this);

    expect(Relation::morphMap())->not->toHaveKey('left-behind');
});
