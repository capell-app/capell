<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Diagnostics;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorReportData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Filesystem\AbsolutePath;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Marketplace\ExtensionCommercialPolicy;
use Capell\Core\Support\Security\PublicOutputRules;
use Capell\Core\Support\Themes\ThemeAssetUrlInspector;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Finder\SplFileInfo;
use Throwable;

/**
 * @method static DoctorReportData run(string $theme, ?string $path = null)
 */
final class BuildThemeDoctorReportAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ManifestLoader $manifestLoader) {}

    public function handle(string $theme, ?string $path = null): DoctorReportData
    {
        $themePath = $this->themePath($theme, $path);
        $checks = collect([
            $this->identified($this->checkManifest($theme, $themePath), 'theme.manifest.valid', DoctorCheckSeverity::Critical),
            $this->identified($this->checkComposerJson($themePath), 'theme.composer.present', DoctorCheckSeverity::Critical),
            $this->identified($this->checkViewsDirectory($themePath), 'theme.views.present', DoctorCheckSeverity::Critical),
            $this->identified($this->checkSafeAssetUrls($themePath), 'theme.asset-urls.safe', DoctorCheckSeverity::Critical),
            ...$this->checkPublicOutputRules($themePath),
            $this->identified($this->checkRuntimeRegistry($theme, $themePath), 'theme.runtime.registered', DoctorCheckSeverity::Critical),
        ]);

        return DoctorReportData::fromChecks($checks);
    }

    private function identified(
        DoctorCheckResultData $check,
        string $id,
        DoctorCheckSeverity $severity,
    ): DoctorCheckResultData {
        return new DoctorCheckResultData(
            label: $check->label,
            passed: $check->passed,
            message: $check->message,
            remediation: $check->remediation,
            id: $id,
            severity: $severity,
            evidence: $check->evidence,
        );
    }

    private function themePath(string $theme, ?string $path): string
    {
        if (is_string($path) && $path !== '') {
            return AbsolutePath::is($path) ? $path : base_path($path);
        }

        return base_path('packages/' . $theme);
    }

    private function checkManifest(string $theme, string $themePath): DoctorCheckResultData
    {
        $manifestPath = rtrim($themePath, DIRECTORY_SEPARATOR) . '/capell.json';

        try {
            $manifest = $this->manifestLoader->load($manifestPath);
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.theme.manifest_label'),
                passed: false,
                message: $throwable->getMessage(),
                remediation: (string) __('capell-core::doctor.theme.manifest_remediation', ['command' => sprintf('php artisan capell:make:theme %s --local', $theme)]),
            );
        }

        if ($manifest->kind !== 'theme') {
            return new DoctorCheckResultData((string) __('capell-core::doctor.theme.manifest_label'), false, (string) __('capell-core::doctor.theme.manifest_kind'), (string) __('capell-core::doctor.theme.manifest_kind_remediation'));
        }

        if ($manifest->themeKey !== $theme) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.theme.manifest_label'),
                passed: false,
                message: (string) __('capell-core::doctor.theme.manifest_key', ['found' => (string) $manifest->themeKey, 'expected' => $theme]),
                remediation: (string) __('capell-core::doctor.theme.manifest_key_remediation'),
            );
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.theme.manifest_label'), true, (string) __('capell-core::doctor.theme.manifest_passed', ['theme' => $theme]));
    }

    private function checkComposerJson(string $themePath): DoctorCheckResultData
    {
        $composerPath = rtrim($themePath, DIRECTORY_SEPARATOR) . '/composer.json';

        if (! File::exists($composerPath)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.theme.composer_label'), false, (string) __('capell-core::doctor.theme.composer_missing'), (string) __('capell-core::doctor.theme.composer_remediation'));
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.theme.composer_label'), true, (string) __('capell-core::doctor.theme.composer_passed'));
    }

    private function checkViewsDirectory(string $themePath): DoctorCheckResultData
    {
        $viewsPath = rtrim($themePath, DIRECTORY_SEPARATOR) . '/resources/views';

        if (! File::isDirectory($viewsPath)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.theme.views_label'), false, (string) __('capell-core::doctor.theme.views_missing'), (string) __('capell-core::doctor.theme.views_remediation'));
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.theme.views_label'), true, (string) __('capell-core::doctor.theme.views_passed'));
    }

    private function checkSafeAssetUrls(string $themePath): DoctorCheckResultData
    {
        $viewsPath = rtrim($themePath, DIRECTORY_SEPARATOR) . '/resources/views';

        if (! File::isDirectory($viewsPath)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.theme.assets_label'), true, (string) __('capell-core::doctor.theme.assets_skipped'));
        }

        $unsafeFiles = Collection::make(File::allFiles($viewsPath))
            ->filter(fn (SplFileInfo $file): bool => Str::endsWith($file->getFilename(), '.blade.php'))
            ->filter(function (SplFileInfo $file): bool {
                $contents = (string) File::get($file->getPathname());

                return ThemeAssetUrlInspector::containsRootRelativeAssetUrl($contents);
            })
            ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
            ->values()
            ->all();

        if ($unsafeFiles !== []) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.theme.assets_label'),
                passed: false,
                message: (string) __('capell-core::doctor.theme.assets_unsafe', ['files' => implode(', ', $unsafeFiles)]),
                remediation: (string) __('capell-core::doctor.theme.assets_remediation'),
            );
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.theme.assets_label'), true, (string) __('capell-core::doctor.theme.assets_passed'));
    }

    /**
     * One check per public-output rule, so the report lists all four with pass or fail.
     *
     * @return list<DoctorCheckResultData>
     */
    private function checkPublicOutputRules(string $themePath): array
    {
        return array_map(fn (array $rule): DoctorCheckResultData => $this->identified(
            new DoctorCheckResultData(
                label: $this->publicOutputRuleLabel($rule['id']),
                passed: $rule['violations'] === [],
                message: $rule['violations'] === []
                    ? (string) __('capell-core::doctor.theme.rule_passed')
                    : implode('; ', $rule['violations']) . '.',
                remediation: $rule['violations'] === []
                    ? null
                    : (string) __('capell-core::doctor.theme.rule_remediation', ['url' => PublicOutputRules::DOCS_URL]),
            ),
            'theme.public-output.' . $rule['id'],
            DoctorCheckSeverity::Critical,
        ), new PublicOutputRules()->check($themePath));
    }

    private function publicOutputRuleLabel(string $rule): string
    {
        return (string) match ($rule) {
            'editing-controls' => __('capell-core::doctor.theme_rules.editing-controls'),
            'record-details' => __('capell-core::doctor.theme_rules.record-details'),
            'queries' => __('capell-core::doctor.theme_rules.queries'),
            'diagnostics' => __('capell-core::doctor.theme_rules.diagnostics'),
            default => $rule,
        };
    }

    private function checkRuntimeRegistry(string $theme, string $themePath): DoctorCheckResultData
    {
        if (! app()->bound(ThemeRegistry::class)) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.theme.registry_label'), true, (string) __('capell-core::doctor.theme.registry_unbound'));
        }

        $registry = resolve(ThemeRegistry::class);

        if (! $registry->has($theme)) {
            $gated = $this->bootstrapRuntimeProviders($theme, $themePath);
            if ($gated instanceof DoctorCheckResultData) {
                return $gated;
            }
        }

        if (! $registry->has($theme)) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.theme.registry_label'),
                passed: false,
                message: (string) __('capell-core::doctor.theme.registry_missing', ['theme' => $theme]),
                remediation: (string) __('capell-core::doctor.theme.registry_remediation'),
            );
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.theme.registry_label'), true, (string) __('capell-core::doctor.theme.registry_passed'));
    }

    private function bootstrapRuntimeProviders(string $theme, string $themePath): ?DoctorCheckResultData
    {
        try {
            $manifest = $this->manifestLoader->load(rtrim($themePath, DIRECTORY_SEPARATOR) . '/capell.json');

            $policy = resolve(ExtensionCommercialPolicy::class);
            if ($policy->enforcing()) {
                $name = $manifest->name;
                $packages = CapellCore::getPackages(withoutCore: false);
                $lifecycle = resolve(ExtensionLifecycleRepository::class);
                $unregistered = ! CapellCore::hasPackage($name)
                    && $policy->requiresAuthorisation($name, $lifecycle->record($name, $packages));

                if ($unregistered || ! $lifecycle->commerciallyAuthorised($name, $packages)) {
                    return new DoctorCheckResultData(
                        label: (string) __('capell-core::doctor.theme.registry_label'),
                        passed: false,
                        message: $unregistered
                            ? (string) __('capell-core::health.doctor.theme_providers_unregistered', ['theme' => $theme])
                            : (string) __('capell-core::health.doctor.theme_providers_gated', ['theme' => $theme]),
                        remediation: $unregistered
                            ? (string) __('capell-core::health.doctor.theme_providers_unregistered_remediation')
                            : (string) __('capell-core::health.doctor.theme_providers_gated_remediation'),
                    );
                }
            }

            foreach ($manifest->providers->runtime as $provider) {
                if (class_exists($provider)) {
                    app()->register($provider);
                }
            }
        } catch (Throwable) {
            // Runtime provider bootstrapping is best-effort; the registry check reports the failed registration.
        }

        return null;
    }
}
