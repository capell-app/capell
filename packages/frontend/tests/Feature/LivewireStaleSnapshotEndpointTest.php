<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * A page rendered before a Livewire upgrade keeps snapshots without the memo fields the new
 * release requires (Livewire 4.4.10 added origin and route). The stale snapshot reload script
 * turns a 404 into a reload prompt, and no other answer, as its own JavaScript test holds
 * (tests/JavaScript/livewire-stale-snapshot-reload.test.mjs). So the endpoint has to answer 404.
 */
/** @return array<string, mixed> */
function staleSnapshotProbeSnapshot(string $html): array
{
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = json_decode(html_entity_decode($matches[1] ?? throw new RuntimeException('Missing probe snapshot.'), ENT_QUOTES), true);

    return is_array($snapshot) ? $snapshot : throw new RuntimeException('Unreadable probe snapshot.');
}

it('answers a snapshot written before origin and route were required with the 404 the reload script prompts on', function (): void {
    $probe = new class extends Component
    {
        public int $count = 0;

        public function render(): string
        {
            return '<div>Probe count {{ $count }}</div>';
        }
    };
    Livewire::component('stale-snapshot-probe', $probe::class);
    Route::middleware('web')->get('/stale-snapshot-probe', static fn (): string => Blade::render('<livewire:stale-snapshot-probe />'));

    $post = function (array $snapshot): TestResponse {
        app()->forgetScopedInstances();
        Livewire::flushState();

        return $this->postJson(resolve(HandleRequests::class)->getUpdateUri(), ['components' => [[
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'updates' => ['count' => 1],
            'calls' => [],
        ]]], ['X-Livewire' => 'true']);
    };
    $snapshot = staleSnapshotProbeSnapshot((string) $this->get('/stale-snapshot-probe')->assertOk()->getContent());

    // The page as the current release writes it updates normally.
    expect($post($snapshot)->assertOk()->json('components.0.effects.html'))->toContain('Probe count 1');

    // The same page as an older release wrote it: correctly signed, without origin and route.
    $stale = $snapshot;
    unset($stale['checksum'], $stale['memo']['origin'], $stale['memo']['route']);
    $stale['checksum'] = Checksum::generate($stale);

    $post($stale)->assertNotFound();
});
