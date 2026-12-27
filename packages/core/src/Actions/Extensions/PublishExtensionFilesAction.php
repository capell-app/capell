<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Extensions;

use Capell\Core\Actions\Assets\PlaceFinishedStylesAction;
use Capell\Core\Contracts\AdminExtensionFiles;
use Capell\Core\Support\Extensions\ExtensionFileList;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Copies the public files of every active extension, and the admin's files, to where the web server reads them.
 *
 * It works from the providers and panels of this process, so a process that began before the extension was turned on
 * must use PutExtensionFilesInPlaceAction instead.
 *
 * @method static int run()
 */
final class PublishExtensionFilesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly Application $app,
        private readonly Filesystem $files,
        private readonly ExtensionFileList $list,
    ) {}

    /** @return int how many files were missing or older than the package's own */
    public function handle(): int
    {
        $list = $this->list->discover();
        $copied = 0;
        $failed = [];

        foreach ($list as $extension => $files) {
            foreach ($files as $file) {
                if ($this->list->same($file['from'], $file['to'])) {
                    continue;
                }

                try {
                    $this->files->ensureDirectoryExists(dirname($file['to']));
                    $this->files->replace($file['to'], $this->files->get($file['from']), 0o666 & ~umask());
                    $copied++;
                } catch (Throwable $throwable) {
                    $failed[$extension] ??= $throwable->getMessage();
                }
            }
        }

        // One extension's failure must not keep another's files, or the admin's, from being put in place.
        if ($this->app->bound(AdminExtensionFiles::class)) {
            try {
                $this->app->make(AdminExtensionFiles::class)->publish();
            } catch (Throwable $throwable) {
                $failed['admin'] = $throwable->getMessage();
            }
        }

        // A site without Node.js gets the styles of the release it now runs. One with its own build keeps that build.
        try {
            PlaceFinishedStylesAction::run(onlyRefresh: true);
        } catch (Throwable $throwable) {
            $failed['styles'] = $throwable->getMessage();
        }

        $this->list->note($list);

        throw_if($failed !== [], RuntimeException::class, implode(PHP_EOL, array_map(
            static fn (string $name, string $reason): string => (string) __('capell-core::extensions.files.not_copied', ['extension' => $name, 'reason' => $reason]),
            array_keys($failed),
            $failed,
        )));

        return $copied;
    }
}
