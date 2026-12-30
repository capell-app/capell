<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Diagnostics;

use Capell\Admin\Contracts\Diagnostics\SiteAwareSiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Support\Pages\PageAddressReasons;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;
use Override;

/** Names the published pages that visitors cannot open, each with the reason the Pages list gives. */
final readonly class PagesOutOfReachSiteHealthReportExtender implements SiteAwareSiteHealthReportExtender
{
    private const int SHOWN = 5;

    public function __construct(private PageAddressReasons $reasons) {}

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sections(): array
    {
        return $this->sectionsForSite(null);
    }

    /** @return list<DiagnosticSectionData> */
    #[Override]
    public function sectionsForSite(?int $siteId): array
    {
        $query = SiteAccess::current()->query(Page::class)
            ->published()
            ->when($siteId !== null, static fn (Builder $pages): Builder => $pages->where('site_id', $siteId))
            // A page type that is not meant for visitors has nothing to put right.
            ->where(static fn (Builder $pages): Builder => $pages->whereNull('blueprint_id')->orWhereHas('blueprint', static fn (Builder $types): Builder => $types->scopes('accessible')))
            ->whereDoesntHave('pageUrls', $this->opens(...));
        $pages = $query->clone()->with(['pageUrls', 'site.siteDomains'])->orderBy('id')->limit(self::SHOWN + 1)->get();
        $this->reasons->prepare($pages);
        $checks = [];

        foreach ($pages->take(self::SHOWN) as $page) {
            $reason = $this->reasons->of($page);

            if (! $reason instanceof RecordStateData) {
                continue;
            }

            $checks[] = new DiagnosticCheckData(
                status: 'amber',
                label: (string) __('capell-admin::table.page_out_of_reach', ['page' => $page->name]),
                detail: (string) $reason->description,
                fixUrl: Gate::allows('update', $page) ? GetEditPageResourceUrlAction::run($page) : null,
                fixLabel: (string) __('capell-admin::table.page_out_of_reach_open'),
            );
        }

        if ($pages->count() > self::SHOWN) {
            $more = $query->count() - self::SHOWN;
            $checks[] = new DiagnosticCheckData(
                status: 'amber',
                label: trans_choice('capell-admin::table.page_out_of_reach_more', $more, ['count' => $more]),
                detail: (string) __('capell-admin::table.page_out_of_reach_more_help'),
            );
        }

        return $checks === [] ? [] : [new DiagnosticSectionData((string) __('capell-admin::table.page_out_of_reach_section'), $checks)];
    }

    /** An address that is on, is no old address and has a working domain for its language. */
    private function opens(BuilderContract $address): void
    {
        $addresses = TableName::resolve('page_urls');
        $domains = TableName::resolve('site_domains');

        $address->where('status', true)
            ->where(static fn (BuilderContract $type): BuilderContract => $type->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect->value))
            ->whereExists(static fn (QueryBuilder $domain): QueryBuilder => $domain->selectRaw('1')
                ->from($domains)
                ->whereColumn($domains . '.site_id', $addresses . '.site_id')
                ->where($domains . '.status', true)
                ->whereNull($domains . '.deleted_at')
                ->where(static fn (QueryBuilder $language): QueryBuilder => $language
                    ->whereNull($domains . '.language_id')
                    ->orWhereColumn($domains . '.language_id', $addresses . '.language_id')));
    }
}
