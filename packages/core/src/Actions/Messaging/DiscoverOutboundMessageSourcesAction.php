<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Messaging;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\ManifestLoader;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use PhpToken;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Lists the Mailable and Notification classes in installed Capell packages and the host
 * application, so they can be catalogued before they are first sent.
 *
 * Only each installed package's own PSR-4 source directories (from its composer.json) and `app/`
 * are read; the rest of `vendor/` is not scanned. A file is loaded only when its text mentions
 * Mailable or Notification. A Mailable goes out on `mail`. A Notification's channels come from
 * `via()`, which needs a recipient, so its channel stays unknown until it is first sent; no
 * recipient is ever invented to find out.
 *
 * @method static list<OutboundMessageSourceData> run(array<string, CapellManifestData>|null $manifests = null)
 */
class DiscoverOutboundMessageSourcesAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly ManifestLoader $manifestLoader,
    ) {}

    /**
     * @param  array<string, CapellManifestData>|null  $manifests
     * @return list<OutboundMessageSourceData>
     */
    public function handle(?array $manifests = null): array
    {
        $sources = [];

        foreach ($this->roots($manifests ?? $this->manifestLoader->discover()) as [$package, $directory]) {
            foreach ($this->classesIn($directory) as $class) {
                $source = $this->sourceFor($class, $package);

                if ($source instanceof OutboundMessageSourceData) {
                    $sources[$source->key()] = $source;
                }
            }
        }

        ksort($sources);

        return array_values($sources);
    }

    /**
     * @param  array<string, CapellManifestData>  $manifests
     * @return list<array{0: string, 1: string}> package name and source directory
     */
    private function roots(array $manifests): array
    {
        $roots = [];
        $appPath = app_path();

        if (is_dir($appPath)) {
            $roots[] = [ResolveOutboundMessageOwnerAction::APPLICATION, $appPath];
        }

        foreach ($manifests as $manifest) {
            if ($manifest->installPath === null) {
                continue;
            }

            if (! CapellCore::isPackageInstalled($manifest->name)) {
                continue;
            }

            foreach ($this->psr4($manifest->installPath) as $directory) {
                $roots[] = [$manifest->name, $directory];
            }
        }

        return $roots;
    }

    /** @return list<string> source directories */
    private function psr4(string $installPath): array
    {
        $composerPath = rtrim($installPath, '/') . '/composer.json';

        if (! is_file($composerPath)) {
            return [];
        }

        $composer = json_decode((string) file_get_contents($composerPath), true);
        $map = is_array($composer) ? ($composer['autoload']['psr-4'] ?? []) : [];
        $roots = [];

        if (! is_array($map)) {
            return [];
        }

        foreach ($map as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                // Composer accepts "", "./src" and "src/" for the same kind of mapping.
                $relative = trim((string) preg_replace('#^(\./)+#', '', (string) $path), '/');
                $directory = rtrim($installPath, '/') . ($relative === '' ? '' : '/' . $relative);

                if (is_string($prefix) && is_dir($directory) && ! str_contains($prefix, 'Database\\')) {
                    $roots[] = $directory;
                }
            }
        }

        return $roots;
    }

    /** @return list<string> */
    private function classesIn(string $directory): array
    {
        $classes = [];
        // A root mapped to the package directory itself must not walk into its dependencies.
        $finder = Finder::create()->files()->name('*.php')->in($directory)->exclude(['vendor', 'node_modules'])->ignoreUnreadableDirs();

        foreach ($finder as $file) {
            $contents = $file->getContents();

            if (! str_contains($contents, 'Mailable') && ! str_contains($contents, 'Notification')) {
                continue;
            }

            // Name the class by what the file declares, not by its path: a package can nest one
            // PSR-4 root inside another, and the outer root's name for an inner file would make
            // Composer include that file a second time.
            $class = $this->declaredClass($contents);

            if ($class !== null) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    private function declaredClass(string $contents): ?string
    {
        $namespace = '';
        $previous = null;
        $tokens = PhpToken::tokenize($contents);

        foreach ($tokens as $index => $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->is(T_NAMESPACE)) {
                $namespace = '';

                for ($next = $index + 1; isset($tokens[$next]) && ! $tokens[$next]->is([';', '{']); $next++) {
                    if ($tokens[$next]->is([T_NAME_QUALIFIED, T_STRING])) {
                        $namespace .= $tokens[$next]->text;
                    }
                }
            }

            if ($token->is(T_CLASS) && ! $previous?->is([T_NEW, T_DOUBLE_COLON])) {
                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    if ($tokens[$next]->is(T_STRING)) {
                        return ltrim($namespace . '\\' . $tokens[$next]->text, '\\');
                    }

                    if (! $tokens[$next]->isIgnorable()) {
                        break;
                    }
                }
            }

            $previous = $token;
        }

        return null;
    }

    private function sourceFor(string $class, string $package): ?OutboundMessageSourceData
    {
        try {
            if (! class_exists($class)) {
                return null;
            }

            $reflection = new ReflectionClass($class);
        } catch (Throwable) {
            return null;
        }

        if (! $reflection->isInstantiable()) {
            return null;
        }

        if ($reflection->isSubclassOf(Mailable::class)) {
            return new OutboundMessageSourceData(OutboundMessageKind::Mailable, $class, 'mail', $package);
        }

        if ($reflection->isSubclassOf(Notification::class)) {
            return new OutboundMessageSourceData(OutboundMessageKind::Notification, $class, null, $package);
        }

        return null;
    }
}
