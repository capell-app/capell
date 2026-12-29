<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Exceptions\ResourcePageViewReplacementException;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Filament\Pages\BasePage;
use Illuminate\Container\Attributes\Singleton;
use ReflectionClass;
use ReflectionMethod;

/**
 * The Blade views a host application renders in place of a page's own view.
 *
 * Only the view changes. The page class still mounts, authorises, loads its record, runs its
 * actions and saves, so a host restyles a Capell or package page, such as an order's details,
 * without copying or overriding its logic. A page matches by its exact class, in every panel
 * or in the one panel named.
 *
 * @extends AbstractKeyedRegistry<array<string, string>>
 */
#[Singleton]
final class ResourcePageViewRegistry extends AbstractKeyedRegistry
{
    private const string ANY_PANEL = '';

    /**
     * @param  class-string  $page
     */
    public function replace(string $page, string $view, ?string $panel = null): void
    {
        throw_unless(is_subclass_of($page, BasePage::class), ResourcePageViewReplacementException::notAFilamentPage($page));

        foreach (['getView', 'render'] as $method) {
            $declaringClass = new ReflectionMethod($page, $method)->getDeclaringClass()->getName();
            throw_if($declaringClass !== BasePage::class, ResourcePageViewReplacementException::rendersItsOwnView($page, $declaringClass, $method));
        }

        throw_if($panel === '', ResourcePageViewReplacementException::emptyPanel($page));

        // Lookups use the class name PHP reports at runtime, so store that spelling.
        $page = new ReflectionClass($page)->getName();

        $this->setItem($page, [...$this->getItem($page) ?? [], $panel ?? self::ANY_PANEL => $view]);
    }

    public function viewFor(BasePage $page, ?string $panel): ?string
    {
        $views = $this->getItem($page::class) ?? [];

        if ($panel !== null && isset($views[$panel])) {
            return $views[$panel];
        }

        return $views[self::ANY_PANEL] ?? null;
    }

    /** @return array<string, array<string, string>> */
    public function all(): array
    {
        return array_filter($this->allItems(), static fn (array $views): bool => $views !== []);
    }

    public function forget(string $page): void
    {
        if (class_exists($page)) {
            $page = new ReflectionClass($page)->getName();
        }

        $this->setItem($page, []);
    }
}
