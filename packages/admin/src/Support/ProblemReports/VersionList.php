<?php

declare(strict_types=1);

namespace Capell\Admin\Support\ProblemReports;

use Capell\Core\Facades\CapellCore;
use Composer\InstalledVersions;

/** The versions of PHP, Laravel, Capell and its extensions, as a message that may become public can name them. */
final class VersionList
{
    private const string FOUNDATION = '~^capell-app/(?:core|admin|frontend|installer|marketplace|capell)$~';

    public function toMarkdown(): string
    {
        $lines = [
            'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'Laravel ' . $this->version(app()->version()),
            'Capell ' . $this->version(CapellCore::getInstalledPrettyVersion('capell-app/core')),
        ];

        $extensions = array_unique([
            ...array_filter(InstalledVersions::getInstalledPackages(), static fn (string $name): bool => str_starts_with($name, 'capell-app/')),
            ...CapellCore::getInstalledPackages()->keys()->all(),
        ]);
        sort($extensions);
        $others = 0;

        foreach ($extensions as $name) {
            if (preg_match(self::FOUNDATION, $name) === 1) {
                continue;
            }

            // An extension from somebody else can be named after the customer it was made for.
            if (! str_starts_with($name, 'capell-app/')) {
                $others++;

                continue;
            }

            $lines[] = $name . ' ' . $this->version(CapellCore::getInstalledPrettyVersion($name));
        }

        if ($others > 0) {
            $lines[] = trans_choice('capell-admin::report_problem.body_other_extensions', $others, ['count' => $others]);
        }

        return '- ' . implode("\n- ", $lines);
    }

    /** A development version is named after a branch, which can be called anything. */
    private function version(?string $version): string
    {
        return $version !== null && preg_match('~^v?\d+(?:\.\w+)*(?:-(?:alpha|beta|rc)[.\d]*)?$~i', $version) === 1
            ? $version
            : (string) __('capell-admin::report_problem.body_development_version');
    }
}
