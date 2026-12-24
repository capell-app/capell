<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Spatie\Permission\PermissionRegistrar;

/**
 * Keeps a screen's site scope for the whole of a Livewire update.
 *
 * Livewire runs the screen's persistent middleware to its end before it loads the component,
 * so a scope that middleware takes back on its way out is gone when the record is read and the
 * action runs. The scope is held here instead, for the components of that screen only, and given
 * back when the request ends. One request can carry components from more than one screen, so each
 * keeps its own.
 */
final class LivewireSiteScope
{
    /** @var array<string, ?int> */
    private array $siteIds = [];

    /** The update the scope is held for; null when none is held. */
    private ?Request $update = null;

    private int|string|null $original = null;

    public function __construct(
        private readonly HandleRequests $livewire,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /** Whether Livewire is running a screen's middleware again before an update, rather than serving the screen. */
    public function isReplay(Request $request): bool
    {
        return $request !== request() && $this->livewire->isLivewireRoute();
    }

    public function hold(Request $screen, ?int $siteId, ?Model $actor): void
    {
        if (! $this->update instanceof Request) {
            $this->original = PermissionTeamContext::activeTeamId();
            $this->update = request();
        }

        $this->siteIds[$this->key($screen->path())] = $siteId;
        $this->activate($siteId, $actor);
    }

    /** The next component in the request: its own screen's scope, or none that was held for another. */
    public function enter(mixed $path): void
    {
        if (! $this->update instanceof Request) {
            return;
        }

        $key = is_string($path) ? $this->key($path) : '';
        $actor = auth()->user();

        $this->activate(
            array_key_exists($key, $this->siteIds) ? $this->siteIds[$key] : $this->original,
            $actor instanceof Model ? $actor : null,
        );
    }

    /** A request served inside the update, such as a preview, leaves the update's scope in place. */
    public function release(Request $handled): void
    {
        if ($this->update !== $handled) {
            return;
        }

        $actor = auth()->user();
        $this->activate($this->original, $actor instanceof Model ? $actor : null);
        $this->siteIds = [];
        $this->update = null;
        $this->original = null;
    }

    private function activate(int|string|null $teamId, ?Model $actor): void
    {
        $this->registrar->setPermissionsTeamId($teamId);
        // Roles read under another site stay loaded on the person until they are cleared.
        $actor?->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function key(string $path): string
    {
        return trim($path, '/');
    }
}
