<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Admin\Exceptions\ResourcePageViewReplacementException;
use Filament\Pages\BasePage;
use ReflectionMethod;

/**
 * The Blade views a host application renders in place of a page's own view.
 *
 * Only the view changes. The page class still mounts, authorises, loads its record, runs its
 * actions and saves, so a host restyles a Capell or package page, such as an order's details,
 * without copying or overriding its logic. A page matches by its exact class.
 */
final class ResourcePageViewRegistry
{
    /** @var array<class-string<BasePage>, string> */
    private array $views = [];

    /**
     * @param  class-string  $page
     */
    public function replace(string $page, string $view): void
    {
        throw_unless(is_subclass_of($page, BasePage::class), ResourcePageViewReplacementException::notAFilamentPage($page));

        $declaringClass = new ReflectionMethod($page, 'getView')->getDeclaringClass()->getName();
        throw_if($declaringClass !== BasePage::class, ResourcePageViewReplacementException::rendersItsOwnView($page, $declaringClass));

        $this->views[$page] = $view;
    }

    public function viewFor(BasePage $page): ?string
    {
        return $this->views[$page::class] ?? null;
    }

    /** @return array<class-string<BasePage>, string> */
    public function all(): array
    {
        return $this->views;
    }

    public function forget(string $page): void
    {
        unset($this->views[$page]);
    }
}
