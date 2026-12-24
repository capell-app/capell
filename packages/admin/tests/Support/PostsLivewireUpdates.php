<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Admin\Tests\AdminTestCase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use RuntimeException;

/**
 * Sends screens back to Livewire's own address, as a browser does. Livewire::test() skips the panel's
 * middleware, which is where the site a person works on is chosen.
 *
 * @mixin AdminTestCase
 */
trait PostsLivewireUpdates
{
    /**
     * The state of every Livewire component on a page, as the browser receives it.
     *
     * @return list<string>
     */
    private function snapshots(string $html): array
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);

        return array_map(static fn (string $snapshot): string => html_entity_decode((string) $snapshot, ENT_QUOTES), $matches[1]);
    }

    /** @param  class-string  $component */
    private function snapshotOf(string $component, string $url): string
    {
        return array_find(
            $this->snapshots((string) $this->get($url)->assertOk()->getContent()),
            static fn (string $snapshot): bool => json_decode((string) $snapshot, true)['memo']['name'] === $component,
        ) ?? throw new RuntimeException($component . ' was not on the page.');
    }

    /** @param  list<array<string, mixed>>  $components */
    private function update(array $components): TestResponse
    {
        // A browser's next request starts afresh; the test's application would keep what the last one left.
        Livewire::flushState();
        $this->app->forgetScopedInstances();

        return $this->postJson(resolve(HandleRequests::class)->getUpdateUri(), ['components' => $components], ['X-Livewire' => 'true']);
    }
}
