<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Extensions;

use Capell\Core\Actions\Assets\PlaceFinishedStylesAction;
use Capell\Core\Support\Extensions\ExtensionFileList;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Run this after an extension was installed, updated or turned on, once for all of them. Without its public files a
 * page asks for scripts and styles that answer 404, and without the admin's files so does the admin.
 *
 * It always runs in a fresh process: this one began before the extension was on, so its panels and providers do not
 * know every file the extension brings.
 *
 * A failure is reported and answered with false rather than thrown: the extension itself is in place. Tell the owner
 * COMMAND, which finishes the work.
 *
 * @method static bool run(?callable $onLine = null)
 */
class PutExtensionFilesInPlaceAction
{
    use AsFake;
    use AsObject;

    public const string COMMAND = 'php artisan capell:extension-files';

    /** @param (callable(string): void)|null $onLine */
    public function handle(?callable $onLine = null): bool
    {
        $output = [];

        try {
            if (resolve(ExtensionFileList::class)->activeExtensions() === []) {
                // Only Capell's own finished styles can be older than this release, and this process knows those.
                PlaceFinishedStylesAction::run(onlyRefresh: true);

                return true;
            }

            $exitCode = resolve(ArtisanSubprocessRunner::class)->run(
                ['capell:extension-files', '--no-interaction'],
                static function (string $line) use (&$output, $onLine): void {
                    $output[] = $line;

                    if ($onLine !== null) {
                        $onLine($line);
                    }
                },
            );

            throw_if($exitCode !== 0, RuntimeException::class, sprintf('Putting extension files in place exited with %d. %s', $exitCode, implode(' ', $output)));
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        return true;
    }
}
