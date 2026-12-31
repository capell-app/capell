<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Support\Navigation\ExtensionPageMenu;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Content\RecordTypeName;
use Composer\InstalledVersions;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use ReflectionClass;
use Throwable;

/**
 * Lists what an installed extension adds to this admin panel, as links a site
 * owner can follow: the resources and pages its own code registers in the
 * panel, plus any pages it declares for extension management.
 *
 * @method static list<array{label: string, url: string, description: string|null}> run(array<string, mixed> $record)
 */
final class ResolveExtensionAdminLinksAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $record
     * @return list<array{label: string, url: string, description: string|null}>
     */
    public function handle(array $record): array
    {
        if (($record['installed'] ?? false) !== true) {
            return [];
        }

        $packageName = is_string($record['packageName'] ?? null) ? $record['packageName'] : '';
        $links = [
            ...$this->panelLinks($this->installPath($packageName)),
            ...$this->declaredLinks($record),
        ];

        return array_values(collect($links)->unique('url')->values()->all());
    }

    private function installPath(string $packageName): ?string
    {
        if ($packageName === '') {
            return null;
        }

        // Composer knows where a normal install lives; a package Capell
        // registered from elsewhere (a monorepo or a local path) carries its own.
        $path = InstalledVersions::isInstalled($packageName) ? InstalledVersions::getInstallPath($packageName) : null;
        $path ??= CapellCore::hasPackage($packageName) ? CapellCore::getPackage($packageName)->path : null;
        $realPath = is_string($path) ? realpath($path) : false;

        if (! is_string($realPath)) {
            return null;
        }

        $installPath = rtrim($realPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $appPath = realpath(base_path());

        // A path that holds the whole application would claim every screen.
        if (is_string($appPath) && str_starts_with($appPath . DIRECTORY_SEPARATOR, $installPath)) {
            return null;
        }

        return $installPath;
    }

    /**
     * @return list<array{label: string, url: string, description: string|null}>
     */
    private function panelLinks(?string $installPath): array
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($installPath === null || $panel === null) {
            return [];
        }

        $links = [];

        foreach ($panel->getResources() as $resource) {
            if (! $this->belongsTo($resource, $installPath)) {
                continue;
            }

            $link = $this->resourceLink($resource);

            if ($link !== null) {
                $links[] = $link;
            }
        }

        foreach ($panel->getPages() as $page) {
            if (! $this->belongsTo($page, $installPath)) {
                continue;
            }

            $link = $this->pageLink($page);

            if ($link !== null) {
                $links[] = $link;
            }
        }

        return $links;
    }

    private function belongsTo(string $class, string $installPath): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        $file = new ReflectionClass($class)->getFileName();
        $realFile = is_string($file) ? realpath($file) : false;

        return is_string($realFile) && str_starts_with($realFile, $installPath);
    }

    /**
     * @param  class-string  $resource
     * @return array{label: string, url: string, description: string|null}|null
     */
    private function resourceLink(string $resource): ?array
    {
        if (! is_a($resource, Resource::class, true)) {
            return null;
        }

        try {
            if (! $resource::shouldRegisterNavigation() || ! $resource::canAccess()) {
                return null;
            }

            return [
                'label' => $this->plain($resource::getNavigationLabel()),
                'url' => $resource::getUrl(),
                'description' => __('capell-admin::generic.extension_link_resource', [
                    'items' => RecordTypeName::inSentence($this->plain($resource::getPluralModelLabel())),
                ]),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  class-string  $page
     * @return array{label: string, url: string, description: string|null}|null
     */
    private function pageLink(string $page): ?array
    {
        if (! is_a($page, Page::class, true)) {
            return null;
        }

        try {
            if (resolve(ExtensionPageMenu::class)->hides($page) || ! $page::shouldRegisterNavigation() || ! $page::canAccess()) {
                return null;
            }

            return [
                'label' => $this->plain($page::getNavigationLabel()),
                'url' => $page::getUrl(),
                'description' => null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array{label: string, url: string, description: string|null}>
     */
    private function declaredLinks(array $record): array
    {
        $links = [];
        $primaryUrl = $record['primaryUrl'] ?? null;

        if (is_string($primaryUrl) && $primaryUrl !== '') {
            $links[] = [
                'label' => (string) ($record['label'] ?? $record['packageName'] ?? ''),
                'url' => $primaryUrl,
                'description' => null,
            ];
        }

        foreach (is_array($record['secondaryPages'] ?? null) ? $record['secondaryPages'] : [] as $page) {
            if (is_array($page) && is_string($page['url'] ?? null) && is_string($page['label'] ?? null)) {
                $links[] = ['label' => $page['label'], 'url' => $page['url'], 'description' => null];
            }
        }

        return $links;
    }

    private function plain(Htmlable|string|null $value): string
    {
        return $value instanceof Htmlable ? strip_tags($value->toHtml()) : (string) $value;
    }
}
