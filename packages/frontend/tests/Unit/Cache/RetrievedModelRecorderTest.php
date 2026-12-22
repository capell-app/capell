<?php

declare(strict_types=1);

use Capell\Frontend\Support\Cache\RetrievedModelRecorder;
use Capell\Frontend\Tests\Fixtures\PublicNotice;

function recordedNotice(int $id, mixed $from = null, mixed $until = null): PublicNotice
{
    return (new PublicNotice)->setRawAttributes(['id' => $id, 'visible_from' => $from, 'visible_until' => $until]);
}

it('keeps the nearest date still to come', function (): void {
    $this->freezeSecond();
    $recorder = new RetrievedModelRecorder;
    $recorder->start();

    $recorder->retrieved(recordedNotice(1, now()->subDay()->toDateTimeString(), now()->addDays(3)->toDateTimeString()));
    $recorder->retrieved(recordedNotice(2, now()->addDay(), now()->addDays(2)));
    $recorder->retrieved(recordedNotice(3, 'whenever', 12));

    expect($recorder->stop())->toBe([
        'identities' => ['fixture_public_notices:1', 'fixture_public_notices:2', 'fixture_public_notices:3'],
        'changesAt' => now()->addDay()->getTimestamp(),
    ]);
});

it('notes nothing while no page is served, nor a record without a key', function (): void {
    $recorder = new RetrievedModelRecorder;
    $recorder->retrieved(recordedNotice(1));
    $recorder->start();
    $recorder->retrieved(new PublicNotice);

    expect($recorder->stop())->toBe(['identities' => [], 'changesAt' => null]);
});

it('gives a render what its request loaded before it, and then starts clean', function (): void {
    $recorder = new RetrievedModelRecorder;
    $recorder->start();
    $recorder->retrieved(recordedNotice(1));
    $recorder->start();
    $recorder->include(null, recordedNotice(2)->setRelation('others', collect([recordedNotice(3)])));

    expect($recorder->depth())->toBe(2)
        ->and($recorder->stop()['identities'])->toBe(['fixture_public_notices:1', 'fixture_public_notices:2', 'fixture_public_notices:3']);

    $recorder->stop();
    $recorder->start();

    expect($recorder->stop()['identities'])->toBe([]);
});
