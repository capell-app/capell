<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Data\Install\InstallHandoffFactsData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\Manifest\ExtensionInstallTipData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\PackageRoleResolver;
use InvalidArgumentException;

/**
 * Short, install-shaped "what next" tips printed after the install handoff table.
 *
 * Every tip is derived from facts the installer already recorded (selected packages,
 * created administrator, first-page state, frontend build state). Nothing here queries
 * the database, and no credential is ever included.
 */
final class InstallHandoffTips
{
    public const string KEY_REVIEW = 'review';

    public const string KEY_FRONTEND_BUILD = 'frontend_build';

    public const string KEY_SIGN_IN = 'sign_in';

    public const string KEY_FIRST_PAGE = 'first_page';

    public const string KEY_DEMO = 'demo';

    public const string KEY_THEME = 'theme';

    public const string KEY_QUEUE_WORKER = 'queue_worker';

    /** The guide every handoff points at for creating or editing the first page. */
    public const string FIRST_PAGE_GUIDE_URL = 'https://docs.capell.app/getting-started/create-your-first-page/';

    private const int MAX_PACKAGE_TIPS = 2;

    /**
     * Tip variants a package may name in its manifest `install.tips`. Each is a translation key
     * written out in {@see self::tip()}; a variant outside this list is ignored, so a manifest
     * can never break the handoff with a key Core has no copy for.
     *
     * @var list<string>
     */
    private const array PACKAGE_TIP_VARIANTS = [
        'package_blog',
        'package_form_builder',
        'package_events',
        'package_knowledge_base',
        'package_bookings',
    ];

    /**
     * @param  list<string>  $selectedPackages
     * @return list<array{key: string, label: string, detail: string}>
     */
    public function build(
        InstallInputData $inputData,
        array $selectedPackages,
        bool $completed,
        bool $needsFrontendBuild,
        ?string $adminUrl,
        ?string $adminEmail,
        string $publicUrl,
        string $firstPageStatus,
        bool $addedPages = true,
        ?string $applicationHomeRoute = null,
        ?string $demoUrl = null,
        bool $homeRouteUncertain = false,
    ): array {
        return $this->buildFor(new InstallHandoffFactsData(
            completed: $completed,
            needsFrontendBuild: $needsFrontendBuild,
            adminUrl: $adminUrl,
            adminEmail: $adminEmail,
            publicUrl: $publicUrl,
            firstPageStatus: $firstPageStatus,
            // Re-running on an existing site can run the sample content steps and add nothing.
            demoContent: $inputData->demoContent && $addedPages,
            existingAccount: $inputData->userId !== null && ! $inputData->newUser instanceof NewUserData,
            selectedThemeKey: $inputData->selectedThemeKey,
            selectedPackages: $selectedPackages,
            applicationHomeRoute: $applicationHomeRoute,
            demoUrl: $demoUrl,
            homeRouteUncertain: $homeRouteUncertain,
        ));
    }

    /**
     * The same tips from recorded facts, for surfaces that no longer hold the install input.
     *
     * @return list<array{key: string, label: string, detail: string}>
     */
    public function buildFor(InstallHandoffFactsData $facts): array
    {
        if (! $facts->completed) {
            return [$this->tip(self::KEY_REVIEW, 'review')];
        }

        $tips = [];

        if ($facts->needsFrontendBuild) {
            $tips[] = $this->tip(self::KEY_FRONTEND_BUILD, 'frontend_build', [
                'command' => 'php artisan capell:frontend-after-install --apply --no-interaction',
            ]);
        }

        $tips[] = $this->signInTip($facts);

        if ($facts->needsFrontendBuild) {
            return $tips;
        }

        $firstPage = $this->firstPageTip($facts);

        if ($firstPage !== null) {
            $tips[] = $firstPage;
        }

        if ($facts->demoContent && $facts->demoUrl !== null) {
            $tips[] = $this->tip(self::KEY_DEMO, 'demo', ['url' => $facts->demoUrl]);
        }

        $theme = $this->themeTip($facts);

        if ($theme !== null) {
            $tips[] = $theme;
        }

        $tips = [...$tips, ...$this->contentPackageTips($facts->selectedPackages)];

        if ($this->jobsWaitForAWorker()) {
            $tips[] = $this->tip(self::KEY_QUEUE_WORKER, 'queue_worker');
        }

        return $tips;
    }

    /** A new Laravel application keeps its jobs in the database, and nothing in it works on them. */
    private function jobsWaitForAWorker(): bool
    {
        $driver = config(sprintf('queue.connections.%s.driver', config()->string('queue.default', 'sync')));

        return is_string($driver) && ! in_array($driver, ['sync', 'deferred', 'background', 'null'], true);
    }

    /**
     * @return array{key: string, label: string, detail: string}
     */
    private function signInTip(InstallHandoffFactsData $facts): array
    {
        if ($facts->adminUrl === null) {
            return $this->tip(self::KEY_SIGN_IN, 'sign_in_no_admin');
        }

        $email = $facts->adminEmail !== null && trim($facts->adminEmail) !== '' ? trim($facts->adminEmail) : null;

        if ($email !== null) {
            return $this->tip(self::KEY_SIGN_IN, 'sign_in_as', ['url' => $facts->adminUrl, 'email' => $email]);
        }

        return $this->tip(
            self::KEY_SIGN_IN,
            $facts->existingAccount ? 'sign_in_existing' : 'sign_in',
            ['url' => $facts->adminUrl],
        );
    }

    /**
     * @return array{key: string, label: string, detail: string}|null
     */
    private function firstPageTip(InstallHandoffFactsData $facts): ?array
    {
        // The application's own route for / was kept, so Capell's home page is published but nobody sees it there.
        if ($facts->applicationHomeRoute !== null && ! InstallMode::isEmbedded() && in_array($facts->firstPageStatus, ['editable', 'present_unverified'], true)) {
            // Without Frontend nothing shows Capell's pages, so taking the route out would leave the address empty.
            return in_array('capell-app/frontend', $facts->selectedPackages, true) || CapellCore::isPackageInstalled('capell-app/frontend')
                ? $this->tip(self::KEY_FIRST_PAGE, 'first_page_application_route', ['route' => $facts->applicationHomeRoute, 'url' => $facts->publicUrl])
                : $this->tip(self::KEY_FIRST_PAGE, 'first_page_no_frontend', ['route' => $facts->applicationHomeRoute]);
        }

        // A nested route, a file that routes/web.php loads or a panel may answer / as well, and only a visit tells.
        if ($facts->homeRouteUncertain && ! InstallMode::isEmbedded() && in_array($facts->firstPageStatus, ['editable', 'present_unverified'], true)) {
            return $this->tip(self::KEY_FIRST_PAGE, 'first_page_uncertain', ['url' => $facts->publicUrl]);
        }

        // Demo pages with an address of their own get their own line; the home page is still the person's to write.
        if ($facts->demoContent && $facts->demoUrl === null && in_array($facts->firstPageStatus, ['editable', 'present_unverified'], true)) {
            return $this->tip(self::KEY_FIRST_PAGE, 'first_page_demo', ['url' => $facts->publicUrl]);
        }

        // The host still answers its own addresses, and only Core and Admin are installed, so nothing shows this page yet.
        if (InstallMode::isEmbedded() && in_array($facts->firstPageStatus, ['editable', 'present_unverified'], true)) {
            return $this->tip(self::KEY_FIRST_PAGE, 'first_page_embedded');
        }

        return match ($facts->firstPageStatus) {
            'editable' => $this->tip(self::KEY_FIRST_PAGE, 'first_page_editable', ['url' => $facts->publicUrl]),
            'present_unverified' => $facts->adminUrl === null
                ? $this->tip(self::KEY_FIRST_PAGE, 'first_page_unverified_no_admin', ['url' => $facts->publicUrl])
                : $this->tip(self::KEY_FIRST_PAGE, 'first_page_unverified', ['url' => $facts->publicUrl, 'admin_url' => $facts->adminUrl]),
            'draft' => $this->tip(self::KEY_FIRST_PAGE, 'first_page_draft', ['url' => $facts->publicUrl]),
            'missing' => $this->tip(self::KEY_FIRST_PAGE, 'first_page_missing'),
            default => null,
        };
    }

    /**
     * @return array{key: string, label: string, detail: string}|null
     */
    private function themeTip(InstallHandoffFactsData $facts): ?array
    {
        $knownPackages = resolve(PackageRoleResolver::class)->knownPackages();

        $themePackage = collect($facts->selectedPackages)
            ->first(fn (string $package): bool => $knownPackages->get($package)?->getKind() === 'theme');

        if (! is_string($themePackage)) {
            $themeKey = is_string($facts->selectedThemeKey) ? trim($facts->selectedThemeKey) : '';

            if ($themeKey === '') {
                return null;
            }

            $themePackage = $knownPackages
                ->first(fn (PackageData $package): bool => $package->getThemeKey() === $themeKey)
                ->name ?? $themeKey;
        }

        return $this->tip(self::KEY_THEME, 'theme', ['package' => $themePackage]);
    }

    /**
     * The tips the selected packages declare in their manifests, lowest priority first, so the
     * first selected entries win the package tip slots.
     *
     * @param  list<string>  $selectedPackages
     * @return list<array{key: string, label: string, detail: string}>
     */
    private function contentPackageTips(array $selectedPackages): array
    {
        $knownPackages = resolve(PackageRoleResolver::class)->knownPackages();

        return array_values(collect($selectedPackages)
            ->unique()
            ->flatMap(fn (string $package): array => array_map(
                static fn (ExtensionInstallTipData $tip): array => ['package' => $package, 'tip' => $tip],
                $knownPackages->get($package)?->installTips() ?? [],
            ))
            ->filter(static fn (array $entry): bool => in_array($entry['tip']->variant, self::PACKAGE_TIP_VARIANTS, true))
            ->sortBy(static fn (array $entry): array => [$entry['tip']->priority, $entry['package']])
            ->take(self::MAX_PACKAGE_TIPS)
            ->map(fn (array $entry): array => $this->tip('package:' . $entry['package'], $entry['tip']->variant))
            ->all());
    }

    /**
     * Translation keys stay literal so the language-key drift check can see every one.
     *
     * @param  array<string, string>  $replace
     * @return array{key: string, label: string, detail: string}
     */
    private function tip(string $key, string $variant, array $replace = []): array
    {
        [$label, $detail] = match ($variant) {
            'review' => [__('capell-core::install.handoff.tips.review.label'), __('capell-core::install.handoff.tips.review.detail', $replace)],
            'frontend_build' => [__('capell-core::install.handoff.tips.frontend_build.label'), __('capell-core::install.handoff.tips.frontend_build.detail', $replace)],
            'sign_in' => [__('capell-core::install.handoff.tips.sign_in.label'), __('capell-core::install.handoff.tips.sign_in.detail', $replace)],
            'sign_in_as' => [__('capell-core::install.handoff.tips.sign_in_as.label'), __('capell-core::install.handoff.tips.sign_in_as.detail', $replace)],
            'sign_in_existing' => [__('capell-core::install.handoff.tips.sign_in_existing.label'), __('capell-core::install.handoff.tips.sign_in_existing.detail', $replace)],
            'sign_in_no_admin' => [__('capell-core::install.handoff.tips.sign_in_no_admin.label'), __('capell-core::install.handoff.tips.sign_in_no_admin.detail', $replace)],
            'first_page_editable' => [__('capell-core::install.handoff.tips.first_page_editable.label'), __('capell-core::install.handoff.tips.first_page_editable.detail', $replace)],
            'first_page_embedded' => [__('capell-core::install.handoff.tips.first_page_embedded.label'), __('capell-core::install.handoff.tips.first_page_embedded.detail')],
            'first_page_unverified' => [__('capell-core::install.handoff.tips.first_page_unverified.label'), __('capell-core::install.handoff.tips.first_page_unverified.detail', $replace)],
            'first_page_unverified_no_admin' => [__('capell-core::install.handoff.tips.first_page_unverified_no_admin.label'), __('capell-core::install.handoff.tips.first_page_unverified_no_admin.detail', $replace)],
            'first_page_draft' => [__('capell-core::install.handoff.tips.first_page_draft.label'), __('capell-core::install.handoff.tips.first_page_draft.detail', $replace)],
            'first_page_missing' => [__('capell-core::install.handoff.tips.first_page_missing.label'), __('capell-core::install.handoff.tips.first_page_missing.detail', $replace)],
            'first_page_demo' => [__('capell-core::install.handoff.tips.first_page_demo.label'), __('capell-core::install.handoff.tips.first_page_demo.detail', $replace)],
            'first_page_application_route' => [__('capell-core::install.handoff.tips.first_page_application_route.label'), __('capell-core::install.handoff.tips.first_page_application_route.detail', $replace)],
            'first_page_uncertain' => [__('capell-core::install.handoff.tips.first_page_uncertain.label'), __('capell-core::install.handoff.tips.first_page_uncertain.detail', $replace)],
            'first_page_no_frontend' => [__('capell-core::install.handoff.tips.first_page_no_frontend.label'), __('capell-core::install.handoff.tips.first_page_no_frontend.detail', $replace)],
            'demo' => [__('capell-core::install.handoff.tips.demo.label'), __('capell-core::install.handoff.tips.demo.detail', $replace)],
            'theme' => [__('capell-core::install.handoff.tips.theme.label'), __('capell-core::install.handoff.tips.theme.detail', $replace)],
            'queue_worker' => [__('capell-core::install.handoff.tips.queue_worker.label'), __('capell-core::install.handoff.tips.queue_worker.detail')],
            'package_blog' => [__('capell-core::install.handoff.tips.package_blog.label'), __('capell-core::install.handoff.tips.package_blog.detail', $replace)],
            'package_form_builder' => [__('capell-core::install.handoff.tips.package_form_builder.label'), __('capell-core::install.handoff.tips.package_form_builder.detail', $replace)],
            'package_events' => [__('capell-core::install.handoff.tips.package_events.label'), __('capell-core::install.handoff.tips.package_events.detail', $replace)],
            'package_knowledge_base' => [__('capell-core::install.handoff.tips.package_knowledge_base.label'), __('capell-core::install.handoff.tips.package_knowledge_base.detail', $replace)],
            'package_bookings' => [__('capell-core::install.handoff.tips.package_bookings.label'), __('capell-core::install.handoff.tips.package_bookings.detail', $replace)],
            default => throw new InvalidArgumentException(sprintf('Unknown install handoff tip variant [%s].', $variant)),
        };

        return ['key' => $key, 'label' => $label, 'detail' => $detail];
    }
}
