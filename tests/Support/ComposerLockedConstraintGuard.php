<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Offline admission checks; registry freshness needs a separate release audit. */
final class ComposerLockedConstraintGuard
{
    /** Exported by the App release verifier: the planner's stable `vendor/name=X.Y.Z` version for each package it publishes. */
    public const string PLANNED_VERSIONS_VARIABLE = 'CAPELL_RELEASE_PLANNED_VERSIONS';

    public static function read(string $path): string
    {
        $contents = file_get_contents($path);

        throw_if($contents === false, RuntimeException::class, $path . ' must be readable.');

        return $contents;
    }

    /** @return array<string, string> */
    public static function versions(string $json, string $source): array
    {
        $lock = self::object($json, $source);
        $versions = [];

        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? null;

            throw_if(! is_array($packages) || ! array_is_list($packages), RuntimeException::class, sprintf('%s %s must be a list.', $source, $section));

            foreach ($packages as $package) {
                throw_if(! is_array($package) || ! is_string($package['name'] ?? null)
                    || ! is_string($package['version'] ?? null), RuntimeException::class, $source . ' packages must contain string names and versions.');

                $versions[$package['name']] = $package['version'];
            }
        }

        throw_if($versions === [], RuntimeException::class, $source . ' contains no locked packages.');

        return $versions;
    }

    public static function sourceCommit(string $source): string
    {
        $variable = 'CAPELL_RELEASE_' . strtoupper($source) . '_COMMIT';
        $commit = getenv($variable);

        throw_if(
            ! is_string($commit) || preg_match('/\A[a-f0-9]{40}\z/', $commit) !== 1,
            RuntimeException::class,
            $variable . ' must name an immutable 40-character commit.',
        );

        return $commit;
    }

    /** @return array<string, string> */
    public static function committedVersions(string $repository, string $commit): array
    {
        throw_if(
            preg_match('/\A[a-f0-9]{40}\z/', $commit) !== 1,
            RuntimeException::class,
            'Lock admission requires an immutable 40-character commit.',
        );

        // Moving fetched refs and concurrent sibling edits cannot change this input.
        $process = new Process(['git', '-C', $repository, 'show', $commit . ':composer.lock']);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $process->setTimeout(300);
        $process->mustRun();

        return self::versions($process->getOutput(), $repository . ' ' . $commit . ':composer.lock');
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{manifest: string, section: string, dependency: string, constraint: string}>
     */
    public static function requirements(string $root, array $paths): array
    {
        $requirements = [];

        foreach ($paths as $path) {
            $manifest = self::object(self::read($root . '/' . $path), $path);

            foreach (['require', 'require-dev'] as $section) {
                $entries = $manifest[$section] ?? [];

                throw_unless(is_array($entries), RuntimeException::class, sprintf('%s %s must be an object.', $path, $section));

                foreach ($entries as $dependency => $constraint) {
                    throw_if(! is_string($dependency) || ! is_string($constraint), RuntimeException::class, sprintf('%s %s must map names to constraint strings.', $path, $section));

                    $requirements[] = [
                        'manifest' => $path,
                        'section' => $section,
                        'dependency' => $dependency,
                        'constraint' => $constraint,
                    ];
                }
            }
        }

        return $requirements;
    }

    /**
     * @param  array<string, array<string, string>>  $locks
     * @return array<string, array{version: string, source: string}>
     */
    public static function highest(array $locks): array
    {
        $highest = [];
        $parser = new VersionParser;

        foreach ($locks as $source => $versions) {
            foreach ($versions as $dependency => $version) {
                if (VersionParser::parseStability($version) !== 'stable') {
                    continue;
                }

                if (! isset($highest[$dependency])
                    || version_compare($parser->normalize($version), $parser->normalize($highest[$dependency]['version']), '>')) {
                    $highest[$dependency] = ['version' => $version, 'source' => $source];
                }
            }
        }

        throw_if($highest === [], RuntimeException::class, 'The locks contain no stable versions.');

        return $highest;
    }

    /**
     * The versions the coordinated release under verification publishes, which it then locks everywhere.
     *
     * The release verifier's plan is authoritative whenever it is exported. Without it (a run outside the
     * release verifier) only capell-app/core is planned, at the next patch after the highest stable Core tag this
     * commit descends from, so a floor raised to the version the next release publishes is admitted and anything
     * above it is not. The fallback assumes a patch release and ignores CAPELL_RELEASE_BUMPS, so a floor raised for a
     * planned minor bump is refused until the verifier exports the plan: it can only refuse more, never admit more.
     *
     * @return array<string, array{version: string, source: string}>
     */
    public static function plannedVersions(string $root): array
    {
        $value = getenv(self::PLANNED_VERSIONS_VARIABLE);

        if (is_string($value) && trim($value) !== '') {
            $source = 'the release plan (' . self::PLANNED_VERSIONS_VARIABLE . ')';

            return array_map(static fn (string $version): array => ['version' => $version, 'source' => $source], self::parsePlannedVersions($value));
        }

        $tag = self::latestStableTag($root);

        if ($tag === null) {
            return [];
        }

        [$major, $minor, $patch] = array_map(intval(...), explode('.', substr($tag, 1)));

        return ['capell-app/core' => [
            'version' => sprintf('%d.%d.%d', $major, $minor, $patch + 1),
            'source' => sprintf('the next patch after Core tag %s (%s is unset)', $tag, self::PLANNED_VERSIONS_VARIABLE),
        ]];
    }

    /** @return array<string, string> */
    public static function parsePlannedVersions(string $value): array
    {
        $versions = [];

        foreach (preg_split('/\s+/', trim($value), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
            throw_if(
                preg_match('~\A([a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*)=(\d+\.\d+\.\d+)\z~', $pair, $match) !== 1,
                RuntimeException::class,
                sprintf("%s entry [%s] must be vendor/name=X.Y.Z, the release planner's stable version.", self::PLANNED_VERSIONS_VARIABLE, $pair),
            );
            throw_if(
                isset($versions[$match[1]]) && $versions[$match[1]] !== $match[2],
                RuntimeException::class,
                sprintf('%s plans %s at both %s and %s.', self::PLANNED_VERSIONS_VARIABLE, $match[1], $versions[$match[1]] ?? '', $match[2]),
            );

            $versions[$match[1]] = $match[2];
        }

        return $versions;
    }

    /**
     * @param  list<array{manifest: string, section: string, dependency: string, constraint: string}>  $requirements
     * @param  array<string, array{version: string, source: string}>  $versions
     * @param  array<string, string>  $holds  Audited explanations, never admission exemptions.
     * @param  array<string, array{version: string, source: string}>  $planned  A newer planned version replaces the locked one: the release publishes it.
     * @return list<string>
     */
    public static function failures(array $requirements, array $versions, array $holds = [], array $planned = []): array
    {
        $failures = [];
        $parser = new VersionParser;

        foreach ($requirements as $requirement) {
            $known = $versions[$requirement['dependency']] ?? null;
            if ($known === null) {
                continue;
            }

            $next = $planned[$requirement['dependency']] ?? null;
            if ($next !== null && version_compare($parser->normalize($next['version']), $parser->normalize($known['version']), '>')) {
                $known = $next;
            }

            if (Semver::satisfies($known['version'], $requirement['constraint'])) {
                continue;
            }

            $failure = sprintf(
                '%s %s %s %s excludes %s from %s.',
                $requirement['manifest'],
                $requirement['section'],
                $requirement['dependency'],
                $requirement['constraint'],
                $known['version'],
                $known['source'],
            );

            if (! isset($planned[$requirement['dependency']]) && str_starts_with($requirement['dependency'], 'capell-app/')) {
                $failure .= sprintf(' No planned %s version is available; if this coordinated release publishes a newer one, supply it in %s.', $requirement['dependency'], self::PLANNED_VERSIONS_VARIABLE);
            }

            if (isset($holds[$requirement['dependency']])) {
                $failure .= ' Audited hold in scripts/composer-major-exceptions.json: ' . $holds[$requirement['dependency']];
            }

            $failures[] = $failure;
        }

        return $failures;
    }

    public static function releaseEnvironment(): bool
    {
        if (filter_var(getenv('CAPELL_RELEASE_ENVIRONMENT'), FILTER_VALIDATE_BOOL)) {
            return true;
        }

        // An explicitly selected release group must never pass by skipping missing siblings.
        $arguments = $_SERVER['argv'] ?? [];

        foreach ($arguments as $index => $argument) {
            $groups = str_starts_with((string) $argument, '--group=')
                ? substr((string) $argument, strlen('--group='))
                : ($argument === '--group' ? ($arguments[$index + 1] ?? '') : '');

            if (in_array('release-environment', explode(',', $groups), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function object(string $json, string $source): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        throw_if(! is_array($decoded) || array_is_list($decoded), RuntimeException::class, $source . ' must contain a JSON object.');

        $object = [];

        foreach ($decoded as $key => $value) {
            throw_unless(is_string($key), RuntimeException::class, $source . ' must contain string keys.');

            $object[$key] = $value;
        }

        return $object;
    }

    private static function latestStableTag(string $root): ?string
    {
        // Only tags this commit descends from: the repository also carries an unrelated v2 lineage.
        $process = new Process(['git', '-C', $root, 'tag', '--list', '--merged', 'HEAD', 'v*']);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $latest = null;

        foreach (preg_split('/\R/', trim($process->getOutput()), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
            if (preg_match('/\Av\d+\.\d+\.\d+\z/', $tag) === 1
                && ($latest === null || version_compare(substr($tag, 1), substr($latest, 1), '>'))) {
                $latest = $tag;
            }
        }

        return $latest;
    }
}
