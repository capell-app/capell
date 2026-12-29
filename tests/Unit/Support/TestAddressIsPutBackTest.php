<?php

declare(strict_types=1);

use Capell\Tests\AbstractTestCase;
use Illuminate\Support\Env;

it('names a test that leaves another site address behind', function (): void {
    $restore = new ReflectionMethod(AbstractTestCase::class, 'restoreSkeletonEnvironment');
    $before = Env::get('APP_URL');
    $server = &$GLOBALS['_SERVER'];
    $original = $server['APP_URL'] ?? null;

    try {
        // Set past Laravel, which then refuses to change it back.
        $server['APP_URL'] = 'http://left-behind.test';

        expect(fn (): mixed => $restore->invoke($this))
            ->toThrow(RuntimeException::class, 'http://left-behind.test')
            ->toThrow(RuntimeException::class, $this->name());
    } finally {
        if ($original === null) {
            unset($server['APP_URL']);
        } else {
            $server['APP_URL'] = $original;
        }
    }

    $restore->invoke($this);

    expect(Env::get('APP_URL'))->toBe($before);
});
