<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Scaffolding;

use Capell\Core\Data\Scaffolding\ThemeScaffoldInputData;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Illuminate\Support\Facades\File;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class ScaffoldThemePackageAction
{
    use AsFake;
    use AsObject;

    /**
     * @throws JsonException
     */
    public function handle(ThemeScaffoldInputData $input): void
    {
        throw_if($input->baseThemePackage === null, RuntimeException::class, 'A scaffolded theme builds on the package that declares the default-theme role, and no installed or catalogue package declares it. Install that package, then scaffold the theme again.');

        if ($input->local) {
            $this->writeLocalManifest($input);
        }

        File::ensureDirectoryExists($input->targetPath);

        File::put(
            $input->targetPath . '/composer.json',
            JsonCodec::encode($this->composerJson($input), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        );

        $this->renderStubDirectory($input);

        if ($input->local) {
            $repository = resolve(LocalAppThemeDefinitionRepository::class);
            if (File::exists($repository->cachePath())) {
                $repository->writeCache();
            }
        }

    }

    private function writeLocalManifest(ThemeScaffoldInputData $input): void
    {
        $repository = resolve(LocalAppThemeDefinitionRepository::class);
        $directory = $repository->themeRootPath() . '/' . $input->themeKey;
        $preview = '/vendor/' . $input->slug . '/preview.svg';
        $description = $input->displayName . ' theme for Capell.';

        File::ensureDirectoryExists($directory);
        $contents = JsonCodec::encode([
            'key' => $input->themeKey,
            'name' => $input->displayName,
            'description' => $description,
            'package' => $input->packageName,
            'previewImage' => $preview,
            'extends' => $input->extends,
            'runtime' => 'blade',
            'presets' => [[
                'key' => 'default',
                'name' => 'Default',
                'description' => 'Default theme preset.',
                'previewImage' => $preview,
                'values' => [],
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        $path = $directory . '/theme.json';
        $handle = @fopen($path, 'x');
        throw_if($handle === false, RuntimeException::class, sprintf('Cannot create local theme manifest [%s]: it already exists or is not writable.', $path));

        try {
            throw_if(fwrite($handle, $contents) !== strlen($contents), RuntimeException::class, sprintf('Cannot write local theme manifest [%s].', $path));
        } finally {
            fclose($handle);
        }

    }

    /**
     * @return array<string, mixed>
     */
    private function composerJson(ThemeScaffoldInputData $input): array
    {
        return [
            'name' => $input->packageName,
            'description' => $input->displayName . ' theme for Capell.',
            'type' => 'library',
            'require' => [
                'capell-app/core' => '^1.0',
                'capell-app/frontend' => '^1.0',
                (string) $input->baseThemePackage => '^1.0',
                'spatie/laravel-package-tools' => '^1.14',
            ],
            'autoload' => [
                'psr-4' => [
                    $input->namespace . '\\' => 'src/',
                ],
            ],
            'autoload-dev' => [
                'psr-4' => [
                    $input->namespace . '\\Tests\\' => 'tests/',
                ],
            ],
            'require-dev' => [
                'orchestra/testbench' => '^11.0',
                'pestphp/pest' => '^5.0',
                'pestphp/pest-plugin-laravel' => '^5.0',
            ],
            'scripts' => [
                'test' => 'pest',
            ],
            // Composer refuses to install Pest until its plugin is allowed.
            'config' => [
                'allow-plugins' => [
                    'pestphp/pest-plugin' => true,
                ],
            ],
            'extra' => [
                'laravel' => [
                    'providers' => [
                        $input->namespace . '\\' . $input->providerClass(),
                    ],
                ],
            ],
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
        ];
    }

    private function renderStubDirectory(ThemeScaffoldInputData $input): void
    {
        $stubDirectory = dirname(__DIR__, 3) . '/stubs/theme/local';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stubDirectory));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($stubDirectory) + 1);
            $relativePath = str_replace('ThemeServiceProvider.php.stub', $input->providerClass() . '.php.stub', $relativePath);
            $targetPath = $input->targetPath . '/' . preg_replace('/\.stub$/', '', $relativePath);

            File::ensureDirectoryExists(dirname((string) $targetPath));
            File::put((string) $targetPath, $this->renderStub($file->getPathname(), $input));
        }
    }

    private function renderStub(string $path, ThemeScaffoldInputData $input): string
    {
        $replacements = [...$input->stubReplacements(), ...$this->noteReplacements($input)];

        return str_replace(
            array_keys($replacements),
            array_values($replacements),
            (string) file_get_contents($path),
        );
    }

    /**
     * @return array<string, string>
     */
    private function noteReplacements(ThemeScaffoldInputData $input): array
    {
        $values = $input->stubReplacements();

        return [
            '{{ runtimeModeNote }}' => $this->renderNote($input->local ? 'runtime-local' : 'runtime-package', $values),
            '{{ locationNote }}' => $input->isOutsideProject() ? $this->renderNote('outside-project', $values) : '',
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function renderNote(string $name, array $values): string
    {
        $note = (string) file_get_contents(dirname(__DIR__, 3) . '/stubs/theme/notes/' . $name . '.md');

        return str_replace(array_keys($values), array_values($values), $note);
    }
}
