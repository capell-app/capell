<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Scaffolding\ScaffoldThemePackageAction;
use Capell\Core\Console\Commands\Concerns\DeprecatesMakerAliases;
use Capell\Core\Console\Commands\Concerns\DescribesCommandOptions;
use Capell\Core\Data\Scaffolding\ThemeScaffoldInputData;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Support\Composer\ComposerProcessEnvironment;
use Capell\Core\Support\Filesystem\AbsolutePath;
use Capell\Core\Support\Packages\PackageRoleResolver;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Command\Command as CommandAlias;

final class MakeThemeCommand extends Command
{
    use DeprecatesMakerAliases;
    use DescribesCommandOptions;

    private const int STEP_TIMEOUT_SECONDS = 900;

    /** @var array<int, string> */
    protected $aliases = ['capell:make-theme'];

    protected $signature = 'capell:make:theme
        {theme? : Theme key, for example equidynamics}
        {--package= : Composer package name, for example vendor/equidynamics-theme}
        {--name= : Human-readable display name}
        {--path=packages : Directory to create the theme package inside}
        {--extends=default : Parent theme key}
        {--local : Scaffold a project-local theme provider without an installed-package runtime gate}
        {--scaffold-only : Create the files and print the setup commands instead of running them}';

    protected $description = 'Create a theme. With only a name it writes one JSON preset for the Foundation theme; with --package, --path, --extends, --local or --scaffold-only it creates a theme package and sets it up.';

    public function handle(ScaffoldThemePackageAction $scaffoldThemePackage): int
    {
        $this->writeCommandIntro('scaffold a Capell theme', $this->enabledOptionDetails([
            'package' => 'a custom Composer package name',
            'name' => 'a custom display name',
            'extends' => 'a parent theme key',
            'local' => 'project-local runtime registration',
        ]));

        $themeKey = $this->resolveThemeKey();

        if ($themeKey === null || $themeKey === '') {
            $this->error('Missing required theme argument. Pass a theme key like equidynamics.');

            return CommandAlias::FAILURE;
        }

        if (! $this->isValidSlug($themeKey)) {
            $this->error('The theme argument must use lowercase letters, numbers, and hyphens.');

            return CommandAlias::FAILURE;
        }

        if (! $this->wantsPackage()) {
            return $this->writePreset($themeKey);
        }

        $packageName = $this->resolvePackageName($themeKey);

        if (! $this->isValidComposerPackageName($packageName)) {
            $this->error('The package name must be a valid Composer package name like vendor/example-theme.');

            return CommandAlias::FAILURE;
        }

        $targetDirectory = $this->targetDirectory($packageName);

        if ($targetDirectory === null) {
            $this->error('Missing or unsafe path. Pass --path with a safe package directory inside the current project.');

            return CommandAlias::FAILURE;
        }

        if (file_exists($targetDirectory) && ! is_dir($targetDirectory)) {
            $this->error(sprintf('The target path "%s" already exists and is not a directory.', $targetDirectory));

            return CommandAlias::FAILURE;
        }

        if (is_dir($targetDirectory) && $this->directoryIsNotEmpty($targetDirectory)) {
            $this->error(sprintf('The target directory "%s" already exists and is not empty.', $targetDirectory));

            return CommandAlias::FAILURE;
        }

        if ($this->option('local') === true && file_exists(resource_path(LocalAppThemeDefinitionRepository::THEME_ROOT . '/' . $themeKey . '/theme.json'))) {
            $this->error('A local theme manifest already exists for this key.');

            return CommandAlias::FAILURE;
        }

        $displayName = $this->resolveDisplayName($themeKey);
        $extends = $this->resolveExtends();

        if (! $this->isValidSlug($extends)) {
            $this->error('The parent theme key must use lowercase letters, numbers, and hyphens.');

            return CommandAlias::FAILURE;
        }

        $baseThemePackage = resolve(PackageRoleResolver::class)->packageNameWithRole(PackageRole::DefaultTheme, refreshCatalogue: true);

        if ($baseThemePackage === null) {
            $this->error('A scaffolded theme builds on the package that declares the default-theme role, and none is installed or listed in the Marketplace catalogue. Install that package, then run this again.');

            return CommandAlias::FAILURE;
        }

        $namespace = $this->namespaceForPackage($packageName);

        $input = new ThemeScaffoldInputData(
            packageName: $packageName,
            namespace: $namespace,
            slug: Str::of($packageName)->after('/')->replace('_', '-')->slug()->toString(),
            themeKey: $themeKey,
            displayName: $displayName,
            targetPath: $targetDirectory,
            extends: $extends,
            local: $this->option('local') === true,
            projectRoot: getcwd() ?: null,
            baseThemePackage: $baseThemePackage,
        );
        ScaffoldThemePackageAction::run($input);

        $this->info(sprintf('Created Capell theme: %s', $themeKey));
        $this->line($targetDirectory);
        $this->newLine();

        if ($this->option('scaffold-only') === true) {
            $this->line('Next steps:');

            foreach ($input->nextSteps() as $step) {
                $this->line('  ' . $step);
            }

            return CommandAlias::SUCCESS;
        }

        return $this->setUpTheme($input);
    }

    private function wantsPackage(): bool
    {
        return $this->input->hasParameterOption(['--package', '--path', '--extends', '--local', '--scaffold-only'], true);
    }

    private function writePreset(string $themeKey): int
    {
        $path = resource_path('capell/presets/' . $themeKey . '.json');
        $registry = resolve(ThemeRegistry::class);

        if (file_exists($path) || ($registry->has('default') && $registry->definition('default')->preset($themeKey) !== null)) {
            $this->error(sprintf('A preset called "%s" already exists. Choose another name.', $themeKey));

            return CommandAlias::FAILURE;
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'name' => $this->resolveDisplayName($themeKey),
            'description' => '',
            'values' => [
                'primaryColor' => '#1c1917',
                'accentColor' => '#44403c',
                'surfaceColor' => '#fafaf9',
                'foregroundColor' => '#1c1917',
                'headingFont' => 'inter',
                'bodyFont' => 'inter',
                'radius' => 'md',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");

        $this->info(sprintf('Created Capell theme preset: %s', $themeKey));
        $this->line($path);
        $this->line('Edit the colours and fonts in that file, then choose it as a preset of the Foundation theme.');
        $this->line('For a theme with its own templates, run this again with --package.');

        return CommandAlias::SUCCESS;
    }

    /**
     * Runs the setup commands in order, each in its own process so it sees what the one
     * before it changed. The first failure stops the run and lists the commands still to do.
     */
    private function setUpTheme(ThemeScaffoldInputData $input): int
    {
        $commands = $input->setupCommands();
        $printLine = function (string $line): void {
            $this->line('  ' . $line);
        };

        foreach ($commands as $index => $command) {
            $this->line('→ ' . $input->commandLine($command));

            $exitCode = $command['tool'] === 'composer'
                ? $this->runComposer($command['arguments'], $printLine)
                : resolve(ArtisanSubprocessRunner::class)->run([...$command['arguments'], '--no-interaction'], $printLine, timeout: self::STEP_TIMEOUT_SECONDS);

            if ($exitCode !== CommandAlias::SUCCESS) {
                $this->error(sprintf('The theme files are in place, but this step failed: %s', $input->commandLine($command)));
                $this->line('Fix the problem shown above, then run the remaining steps:');

                foreach (array_slice($commands, $index) as $remaining) {
                    $this->line('  ' . $input->commandLine($remaining));
                }

                return CommandAlias::FAILURE;
            }
        }

        $this->newLine();
        $this->info(sprintf('%s is installed and is the live theme of the default site.', $input->displayName));
        $this->line(sprintf('Edit the footer view and stylesheet in %s/resources, run php artisan capell:frontend-after-install --apply, then reload the site to see your changes.', $input->packageDirectory()));

        return CommandAlias::SUCCESS;
    }

    /**
     * @param  list<string>  $arguments
     * @param  callable(string): void  $onLine
     */
    private function runComposer(array $arguments, callable $onLine): int
    {
        $process = resolve(ProcessFactoryInterface::class)->make(
            ['composer', ...$arguments, '--no-interaction'],
            base_path(),
            ComposerProcessEnvironment::forInstall($_SERVER),
        );
        $process->setTimeout(self::STEP_TIMEOUT_SECONDS);
        $process->run(function (string $type, string $buffer) use ($onLine): void {
            foreach (explode("\n", trim($buffer)) as $line) {
                if ($line !== '') {
                    $onLine($line);
                }
            }
        });

        return $process->getExitCode() ?? CommandAlias::FAILURE;
    }

    private function resolveThemeKey(): ?string
    {
        $themeKey = $this->argument('theme');

        if (is_string($themeKey) && $themeKey !== '') {
            return $themeKey;
        }

        if (! $this->input->isInteractive()) {
            return null;
        }

        $answer = $this->ask('Theme key, for example equidynamics');

        return is_string($answer) ? $answer : null;
    }

    private function resolvePackageName(string $themeKey): string
    {
        $packageName = $this->option('package');

        if (is_string($packageName) && $packageName !== '') {
            return $packageName;
        }

        return 'app/' . $themeKey . '-theme';
    }

    private function resolveDisplayName(string $themeKey): string
    {
        $displayName = $this->option('name');

        if (is_string($displayName) && $displayName !== '') {
            return $displayName;
        }

        return Str::of($themeKey)->replace('-', ' ')->title()->toString();
    }

    private function resolveExtends(): string
    {
        $extends = $this->option('extends');

        return is_string($extends) && $extends !== '' ? $extends : 'default';
    }

    private function targetDirectory(string $packageName): ?string
    {
        $basePath = $this->option('path');

        if (! is_string($basePath)) {
            return null;
        }

        if ($basePath === '' || str_contains($basePath, '..') || str_contains($basePath, "\0")) {
            return null;
        }

        if (! AbsolutePath::is($basePath)) {
            $basePath = getcwd() . DIRECTORY_SEPARATOR . $basePath;
        }

        return rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . Str::after($packageName, '/');
    }

    private function directoryIsNotEmpty(string $directory): bool
    {
        $items = scandir($directory);

        return $items !== false && array_values(array_diff($items, ['.', '..'])) !== [];
    }

    private function isValidSlug(string $value): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $value) === 1;
    }

    private function isValidComposerPackageName(string $packageName): bool
    {
        if (str_contains($packageName, '..') || str_contains($packageName, '\\')) {
            return false;
        }

        return preg_match('/^[a-z0-9](?:[a-z0-9_.-]*[a-z0-9])?\/[a-z0-9](?:[a-z0-9_.-]*[a-z0-9])?$/', $packageName) === 1;
    }

    private function namespaceForPackage(string $packageName): string
    {
        return collect(explode('/', $packageName))
            ->map(static fn (string $part): string => Str::studly(str_replace(['-', '_', '.'], ' ', $part)))
            ->implode('\\');
    }
}
