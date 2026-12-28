<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Support\Install\ViteInputsHelper;
use Capell\Core\Support\Packages\PackageInstallRoot;
use Capell\Core\Support\Patching\JavascriptComments;
use Capell\Frontend\Support\Assets\FrontendVitePluginRegistry;
use Capell\Frontend\Support\Assets\ViteConfigurationLocator;
use Capell\Frontend\Support\Assets\ViteConfigurationScanner;
use Illuminate\Filesystem\Filesystem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class IntegrateViteInputsAction
{
    use AsFake;
    use AsObject;

    private const string HELPER = 'resources/js/capell-vite-inputs.js';

    /** A Vite import of the helper from any vendor/capell-app location, split or aggregate. */
    private const string HELPER_IMPORT_PATTERN = '~(from\s+([\'"]))(\./vendor/capell-app/[^\'"]*/resources/js/capell-vite-inputs\.js)(\2)~';

    public function __construct(
        private readonly Filesystem $files,
        private readonly FrontendVitePluginRegistry $pluginRegistry,
    ) {}

    /** The helper's path as the application's Vite configuration imports it. */
    public static function helperImportPath(): string
    {
        return './' . PackageInstallRoot::relativeToApplication('capell-app/frontend', self::HELPER);
    }

    public function handle(): string
    {
        $path = new ViteConfigurationLocator($this->files)->find();

        throw_unless(is_string($path), RuntimeException::class, 'No supported Vite configuration file was found.');

        $contents = $this->files->get($path);
        $updated = $this->repairHelperImport($contents);
        $updated = $this->integrateInputs($updated);
        $updated = $this->integratePlugins($updated);

        if ($updated !== $contents) {
            $this->files->put($path, $updated);
        }

        return $path;
    }

    private function import(): string
    {
        return sprintf("import { capellViteInputs } from '%s';", self::helperImportPath());
    }

    private function importWithPlugins(): string
    {
        return sprintf("import { capellViteInputs, capellVitePlugins } from '%s';", self::helperImportPath());
    }

    /**
     * Points an existing helper import at the installed helper when the file it names is missing,
     * such as the split-layout path written into a host installed from capell-app/capell.
     */
    private function repairHelperImport(string $contents): string
    {
        $expected = self::helperImportPath();

        $repaired = preg_replace_callback(
            self::HELPER_IMPORT_PATTERN,
            fn (array $match): string => $match[3] === $expected || $this->files->exists(base_path($match[3]))
                ? $match[0]
                : $match[1] . $expected . $match[4],
            $contents,
        );

        return is_string($repaired) ? $repaired : $contents;
    }

    private function integrateInputs(string $contents): string
    {
        if (ViteInputsHelper::isIntegrated($contents)) {
            return $contents;
        }

        $updated = ViteInputsHelper::isUsed($contents) ? $contents : $this->addInputs($contents);

        // A second import of the same name would stop the build.
        return ViteInputsHelper::isImported($contents) ? $updated : $this->import() . PHP_EOL . $updated;
    }

    private function addInputs(string $contents): string
    {
        $arrayStart = $this->inputArrayStart($contents);

        throw_if(
            $arrayStart === null,
            RuntimeException::class,
            'The Vite input array is customised and could not be updated automatically.',
        );

        return substr_replace($contents, $this->helperInsertion($contents, $arrayStart, '...capellViteInputs()'), $arrayStart, 0);
    }

    /** The offset just after the `[` of Laravel's input array, or null when there is no such array. */
    private function inputArrayStart(string $contents): ?int
    {
        $code = JavascriptComments::blank($contents);

        if (preg_match('/\binput\s*:\s*\[(?=[^\]]*[\'"]resources\/(?:css|js)\/)/', $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return $match[0][1] + strlen($match[0][0]);
    }

    /**
     * Adds the helper that loads package-registered Vite plugins, such as the Vue plugin for `.vue`
     * entry points. Configurations are only touched when a package needs a plugin, and only the
     * exported configuration's own `plugins` array is edited.
     */
    private function integratePlugins(string $contents): string
    {
        if ($this->pluginRegistry->all() === [] || preg_match('/\bcapellVitePlugins\s*\(/', ViteConfigurationScanner::code($contents)) === 1) {
            return $contents;
        }

        $arrayEnd = ViteConfigurationScanner::topLevelPluginsArrayEnd($contents);

        throw_if(
            $arrayEnd === null || ! str_contains(JavascriptComments::blank($contents), $this->import()),
            RuntimeException::class,
            'The Vite plugins Capell packages need could not be added automatically. Import capellVitePlugins from capell-vite-inputs.js and add capellVitePlugins() to the plugins array of your Vite configuration.',
        );

        $updated = substr_replace($contents, $this->helperInsertion($contents, $arrayEnd, 'capellVitePlugins()'), $arrayEnd, 0);

        return str_replace($this->import(), $this->importWithPlugins(), $updated);
    }

    /**
     * An array written one entry per line gets the helper on its own line at the
     * entries' indentation; an inline array gets it inline. Neither leaves trailing spaces.
     */
    private function helperInsertion(string $contents, int $arrayStart, string $call): string
    {
        if (preg_match('/\G[ \t]*\r?\n([ \t]*)\S/', $contents, $nextLine, 0, $arrayStart) !== 1) {
            return $call . ', ';
        }

        $lineBreak = str_contains(substr($contents, $arrayStart, strlen($nextLine[0])), "\r\n") ? "\r\n" : "\n";

        return $lineBreak . $nextLine[1] . $call . ',';
    }
}
