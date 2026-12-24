<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Reports;

use Capell\Admin\Contracts\Reports\BuildsReportSnapshot;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Data\Reports\ReportMetricData;
use Capell\Admin\Data\Reports\ReportSnapshotData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Permissions\SiteAccess;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildPublishingReadinessReportAction implements BuildsReportSnapshot
{
    use AsFake;
    use AsObject;

    private const int FINDING_LIMIT = 50;

    private const int PAGE_CHUNK_SIZE = 200;

    public function handle(): ReportSnapshotData
    {
        $findings = [];
        $blockedPageIds = [];
        $warningPageIds = [];
        $scheduledPageIds = [];
        $pageCount = 0;
        $totalFindingCount = 0;
        $bySite = [];

        foreach ($this->pages() as $page) {
            $pageCount++;
            $rawFindings = $this->findingsForPage($page);
            $pageFindings = array_map(
                fn (ReportFindingData $finding, int $index): ReportFindingData => $finding->withId('publishing-' . $page->getKey() . '-' . $index),
                $rawFindings,
                array_keys($rawFindings),
            );

            if ($page->publishVisibilityState() === PublishVisibilityStateEnum::scheduled) {
                $scheduledPageIds[$page->getKey()] = true;
            }

            foreach ($pageFindings as $finding) {
                $totalFindingCount++;
                $bySite[(int) $page->site_id][] = $finding;

                if ($finding->severity === ReportFindingSeverity::Critical) {
                    $blockedPageIds[$page->getKey()] = true;
                }

                if ($finding->severity === ReportFindingSeverity::Warning) {
                    $warningPageIds[$page->getKey()] = true;
                }

                if (count($findings) < self::FINDING_LIMIT) {
                    $findings[] = $finding;
                }
            }
        }

        $siteIds = array_values(SiteAccess::current()->query(Site::class)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        resolve(ReportFindingStore::class)->replaceMany(ReportFindingCategory::PublishingReadiness, $siteIds, $bySite);

        $visibleWarningPageIds = array_diff_key($warningPageIds, $blockedPageIds);
        $readyPages = max(0, $pageCount - count($blockedPageIds) - count($visibleWarningPageIds));

        if ($totalFindingCount > self::FINDING_LIMIT) {
            $findings[] = new ReportFindingData(
                severity: ReportFindingSeverity::Info,
                title: __('capell-admin::reports.publishing_readiness_more_findings_title'),
                description: __('capell-admin::reports.publishing_readiness_more_findings_description', [
                    'count' => self::FINDING_LIMIT,
                ]),
            );
        }

        return new ReportSnapshotData(
            key: 'core.publishing_readiness',
            emptyState: __('capell-admin::reports.empty_state_publishing_readiness'),
            emptyDescription: __('capell-admin::reports.empty_checked_publishing_readiness'),
            metrics: [
                new ReportMetricData(
                    label: __('capell-admin::reports.publishing_readiness_metric_pages_checked'),
                    value: $pageCount,
                    description: __('capell-admin::reports.publishing_readiness_metric_pages_checked_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.publishing_readiness_metric_ready_pages'),
                    value: $readyPages,
                    description: __('capell-admin::reports.publishing_readiness_metric_ready_pages_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.publishing_readiness_metric_blocked_pages'),
                    value: count($blockedPageIds),
                    description: __('capell-admin::reports.publishing_readiness_metric_blocked_pages_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.publishing_readiness_metric_scheduled_pages'),
                    value: count($scheduledPageIds),
                    description: __('capell-admin::reports.publishing_readiness_metric_scheduled_pages_description'),
                ),
            ],
            findings: $findings,
        );
    }

    /**
     * The Critical findings of the given pages, keyed by page id. Pages without one are left out.
     * The Pages list shows these as a red Blocked badge and the page editor lists them with their
     * fix, so both read the same blockers as this report.
     *
     * @param  list<int|string>  $pageIds
     * @return array<int|string, list<ReportFindingData>>
     */
    public function criticalFindings(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $blockers = [];

        foreach ($this->pages($pageIds) as $page) {
            $critical = $this->findingsForPage($page, criticalOnly: true);

            if ($critical !== []) {
                $blockers[$page->getKey()] = $critical;
            }
        }

        return $blockers;
    }

    /**
     * @param  list<int|string>|null  $pageIds
     * @return LazyCollection<int, Page>
     */
    private function pages(?array $pageIds = null): LazyCollection
    {
        $query = SiteAccess::current()->query(Page::class);

        if ($pageIds !== null) {
            $query->whereKey($pageIds);
        }

        return $query
            ->with([
                'layout:id,name',
                'pageUrls:id,pageable_type,pageable_id,site_id,language_id,status,url,type',
                'pageUrls.language:id,name,code',
                'site:id,name,language_id,admin',
                'site.language:id,name,code',
                'site.siteDomains:id,site_id,language_id,status',
                'site.siteDomains.language:id,name,code',
                'translations:id,translatable_type,translatable_id,language_id,title,content,meta',
                'translations.language:id,name,code',
                'blueprint:id,name,admin',
            ])
            ->latest('updated_at')
            ->select([
                'id',
                'name',
                'blueprint_id',
                'layout_id',
                'site_id',
                'visible_from',
                'visible_until',
                'deleted_at',
                'updated_at',
            ])
            ->lazy(self::PAGE_CHUNK_SIZE);
    }

    /**
     * Each finding is worked out from the eager-loaded page alone, so a batch of pages costs the same
     * queries as one. The edit link is built once per page, and only for a page that has a finding.
     *
     * @return list<ReportFindingData>
     */
    private function findingsForPage(Page $page, bool $criticalOnly = false): array
    {
        $problems = [];
        $critical = ReportFindingSeverity::Critical;

        if (! $page->getRelationValue('blueprint') instanceof Blueprint) {
            $problems[] = [$critical, __('capell-admin::reports.publishing_readiness_missing_blueprint_title'), __('capell-admin::reports.publishing_readiness_missing_blueprint_description'), 'publishing.blueprint.missing', __('capell-admin::publish_panel.blocker_next_blueprint_missing')];
        }

        if (! $page->getRelationValue('layout') instanceof Layout) {
            $problems[] = [$critical, __('capell-admin::reports.publishing_readiness_missing_layout_title'), __('capell-admin::reports.publishing_readiness_missing_layout_description'), 'publishing.layout.missing', __('capell-admin::publish_panel.blocker_next_layout_missing')];
        }

        $visibilityState = $page->publishVisibilityState();

        if ($visibilityState === PublishVisibilityStateEnum::expired) {
            $problems[] = [$critical, __('capell-admin::reports.publishing_readiness_expired_title'), __('capell-admin::reports.publishing_readiness_expired_description', [
                'date' => $this->formatDate($page->visible_until),
            ]), 'publishing.expired', __('capell-admin::reports.publishing_readiness_expired_fix')];
        }

        if ($visibilityState === PublishVisibilityStateEnum::scheduled) {
            $problems[] = [ReportFindingSeverity::Warning, __('capell-admin::reports.publishing_readiness_scheduled_title'), __('capell-admin::reports.publishing_readiness_scheduled_description', [
                'date' => $this->formatDate($page->visible_from),
            ])];
        }

        if ($visibilityState === PublishVisibilityStateEnum::draft) {
            $problems[] = [ReportFindingSeverity::Warning, __('capell-admin::reports.publishing_readiness_draft_title'), __('capell-admin::reports.publishing_readiness_draft_description')];
        }

        foreach ($this->languagesRequiringContent($page) as $language) {
            if (! $this->hasTranslation($page, $language)) {
                $problems[] = [
                    $critical,
                    __('capell-admin::reports.publishing_readiness_missing_translation_title', ['language' => $language->name]),
                    __('capell-admin::reports.publishing_readiness_missing_translation_description', ['language' => $language->name]),
                    'publishing.translation.missing',
                    __('capell-admin::reports.publishing_readiness_missing_translation_fix', ['language' => $language->name]),
                ];
            }
        }

        foreach ($this->languagesRequiringUrls($page) as $language) {
            if (! $this->hasAnyPageUrl($page, $language)) {
                $problems[] = [
                    $critical,
                    __('capell-admin::reports.publishing_readiness_missing_url_title', ['language' => $language->name]),
                    __('capell-admin::reports.publishing_readiness_missing_url_description', ['language' => $language->name]),
                    'publishing.url.active-missing',
                    __('capell-admin::reports.publishing_readiness_missing_url_fix', ['language' => $language->name]),
                ];

                continue;
            }

            if (! $this->hasActivePublicPageUrl($page, $language)) {
                $problems[] = [
                    $critical,
                    __('capell-admin::reports.publishing_readiness_disabled_url_title', ['language' => $language->name]),
                    __('capell-admin::reports.publishing_readiness_disabled_url_description', ['language' => $language->name]),
                    'publishing.url.active-missing',
                    __('capell-admin::reports.publishing_readiness_disabled_url_fix', ['language' => $language->name]),
                ];
            }
        }

        if ($criticalOnly) {
            $problems = array_values(array_filter($problems, static fn (array $problem): bool => $problem[0] === ReportFindingSeverity::Critical));
        }

        if ($problems === []) {
            return [];
        }

        $editUrl = $page->getRelationValue('blueprint') instanceof Blueprint ? GetEditPageResourceUrlAction::run($page) : null;
        $recordLabel = $this->recordLabel($page);

        return array_map(static fn (array $problem): ReportFindingData => new ReportFindingData(
            severity: $problem[0],
            title: (string) $problem[1],
            description: (string) $problem[2],
            recordLabel: $recordLabel,
            actionLabel: __('capell-admin::reports.action_edit_page'),
            url: $editUrl,
            remediation: isset($problem[4]) ? (string) $problem[4] : null,
            evidence: isset($problem[3]) ? ['check' => $problem[3]] : [],
        ), $problems);
    }

    /**
     * @return Collection<int, Language>
     */
    private function languagesRequiringContent(Page $page): Collection
    {
        $defaultLanguage = $this->defaultSiteLanguage($page);

        $languages = $defaultLanguage instanceof Language
            ? collect([$defaultLanguage])
            : collect();

        if (! $this->blueprintRequiresTranslations($page)) {
            return $languages->unique('id')->values();
        }

        return $languages
            ->merge($this->requiredSiteLanguages($page))
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Language>
     */
    private function languagesRequiringUrls(Page $page): Collection
    {
        $requiredLanguages = $this->requiredSiteLanguages($page);

        if ($requiredLanguages->isNotEmpty()) {
            return $requiredLanguages;
        }

        $defaultLanguage = $this->defaultSiteLanguage($page);

        return $defaultLanguage instanceof Language ? collect([$defaultLanguage]) : collect();
    }

    /**
     * @return Collection<int, Language>
     */
    private function requiredSiteLanguages(Page $page): Collection
    {
        $site = $page->getRelationValue('site');

        if (! $site instanceof Site) {
            return collect();
        }

        $siteAdmin = $site->getAttribute('admin');
        $requiredLanguageCodes = is_array($siteAdmin) ? ($siteAdmin['require_translations'] ?? null) : null;

        if (! is_array($requiredLanguageCodes) || $requiredLanguageCodes === []) {
            return collect();
        }

        return $site
            ->getAllLanguages()
            ->filter(fn (Language $language): bool => in_array($language->code, $requiredLanguageCodes, true))
            ->values();
    }

    private function blueprintRequiresTranslations(Page $page): bool
    {
        $blueprint = $page->getRelationValue('blueprint');

        if (! $blueprint instanceof Blueprint) {
            return false;
        }

        $blueprintAdmin = $blueprint->getAttribute('admin');

        return is_array($blueprintAdmin) && (bool) ($blueprintAdmin['require_translations'] ?? false);
    }

    private function defaultSiteLanguage(Page $page): ?Language
    {
        $site = $page->getRelationValue('site');

        if (! $site instanceof Site) {
            return null;
        }

        $language = $site->getRelationValue('language');

        return $language instanceof Language ? $language : null;
    }

    private function hasTranslation(Page $page, Language $language): bool
    {
        return $page->translations->contains(
            fn (Translation $translation): bool => (int) $translation->language_id === (int) $language->id,
        );
    }

    private function hasAnyPageUrl(Page $page, Language $language): bool
    {
        return $page->pageUrls->contains(
            fn (PageUrl $pageUrl): bool => (int) $pageUrl->language_id === (int) $language->id,
        );
    }

    private function hasActivePublicPageUrl(Page $page, Language $language): bool
    {
        return $page->pageUrls->contains(fn (PageUrl $pageUrl): bool => (int) $pageUrl->language_id === (int) $language->id
                && $pageUrl->status
                && $pageUrl->type !== UrlTypeEnum::Redirect);
    }

    private function recordLabel(Page $page): string
    {
        $site = $page->getRelationValue('site');
        $siteName = $site instanceof Site ? $site->name : (string) __('capell-admin::reports.unknown_site');

        return sprintf('%s (%s)', $page->name, $siteName);
    }

    private function formatDate(mixed $date): string
    {
        if ($date instanceof DateTimeInterface) {
            return DisplayDate::dateTime($date);
        }

        return (string) $date;
    }
}
