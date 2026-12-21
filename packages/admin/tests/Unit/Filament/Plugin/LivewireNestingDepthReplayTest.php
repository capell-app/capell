<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Unit\Filament\Plugin;

use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Tests\AdminTestCase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use RuntimeException;

/** A panel route's Livewire update gets the admin nesting limit whatever namespace its component lives in. */
final class LivewireNestingDepthReplayTest extends AdminTestCase
{
    private const string URI = '/admin/nesting-depth-replay';

    public function test_a_component_outside_the_admin_namespaces_rendered_by_a_panel_route_accepts_a_deep_update(): void
    {
        $this->actingAsAdmin();
        $component = new class extends Component
        {
            /** @var array<string, mixed> */
            public array $a = [];

            public function render(): string
            {
                return '<div></div>';
            }
        };
        Livewire::component('nesting-depth.host-component', $component::class);
        $panel = FilamentPanels::get('admin');
        Route::middleware([...$panel->getMiddleware(), ...$panel->getAuthMiddleware()])
            ->group(static fn () => Route::get(self::URI, static fn (): string => Livewire::mount('nesting-depth.host-component')));

        $html = $this->get(self::URI)->assertOk()->getContent();
        throw_unless(is_string($html), RuntimeException::class, 'Expected component HTML.');
        preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = html_entity_decode($matches[1] ?? throw new RuntimeException('Missing Livewire snapshot.'), ENT_QUOTES);
        Livewire::flushState();

        $this->update($snapshot, ['a.b.c.d.e.f.g.h.i.j.k' => 'x'])->assertOk()->assertJsonMissingPath('exception');
    }

    /** @param array<string, mixed> $updates */
    private function update(string $snapshot, array $updates): TestResponse
    {
        return $this->postJson(
            resolve(HandleRequests::class)->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => []]]],
            ['X-Livewire' => 'true'],
        );
    }
}
