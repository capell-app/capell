<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Tables\Columns\Page;

use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Renderables\PageKinds;

use function Filament\Support\generate_href_html;

use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;

class PageSummaryColumn extends TextColumn
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::table.page'))
            ->html()
            ->wrap()
            ->toggleable()
            // The summary carries its own edit and public-page links, so the table must not
            // wrap the cell in the row link as well: an anchor inside an anchor is invalid
            // HTML and browsers re-parse it, moving the visible summary out of the edit link.
            ->disabledClick()
            ->formatStateUsing(fn (?string $state, Page $record): HtmlString => $this->summary($record, $state));
    }

    private function summary(Page $page, ?string $state): HtmlString
    {
        $title = $this->titleMarkup($page, e((string) ($state ?? $page->name)));
        $ancestors = $this->ancestors($page);
        $url = $this->urlMarkup($page);
        $children = $this->children($page);
        $health = $this->health($page);

        $html = <<<HTML
            <div class="capell-page-summary min-w-0 space-y-1.5 py-1.5 text-left">
                {$ancestors}
                <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                    {$title}
                    {$children}
                </div>
                {$url}
                <div class="flex flex-wrap gap-1 text-xs">
                    {$health}
                </div>
            </div>
        HTML;

        return new HtmlString($html);
    }

    private function titleMarkup(Page $page, string $title): string
    {
        $editUrl = $this->hasTable() ? $this->getTable()->getRecordUrl($page) : null;

        if (! is_string($editUrl) || $editUrl === '') {
            return <<<HTML
                <span class="truncate font-medium text-gray-950 dark:text-white">{$title}</span>
            HTML;
        }

        // Filament's own href builder keeps the panel's SPA navigation behaviour that the
        // row link would have applied.
        $href = generate_href_html($editUrl)->toHtml();

        return <<<HTML
            <a {$href} class="truncate font-medium text-gray-950 hover:underline focus-visible:underline focus-visible:outline-none dark:text-white" data-page-summary-edit-link="true">{$title}</a>
        HTML;
    }

    private function urlMarkup(Page $page): string
    {
        if (! AdminSettings::instance()->show_page_list_urls) {
            return '';
        }

        $pageUrl = $this->pageUrl($page);

        if (! $pageUrl instanceof PageUrl) {
            return '';
        }

        $label = e(str($pageUrl->url)->limit(72)->toString());
        // An address that visitors cannot open here is no link: another page may answer there.
        $fullUrl = VisitorAccess::canOpen($page, $pageUrl) ? $this->fullUrl($pageUrl) : null;

        if ($fullUrl === null) {
            return <<<HTML
                <div class="truncate font-mono text-xs text-gray-500 dark:text-gray-400">{$label}</div>
            HTML;
        }

        return <<<HTML
            <a href="{$fullUrl}" target="_blank" rel="noopener noreferrer" class="block truncate font-mono text-xs text-primary-600 hover:underline dark:text-primary-400">{$label}</a>
        HTML;
    }

    private function children(Page $page): string
    {
        if ($page->hasPageHierarchy() === false) {
            return '';
        }

        $childrenCount = (int) $page->getAttribute('children_count');

        if ($childrenCount <= 0) {
            return '';
        }

        $label = e(trans_choice('capell-admin::table.page_children_short', $childrenCount, [
            'count' => $childrenCount,
        ]));

        return <<<HTML
            <span class="rounded-md bg-gray-100 px-1.5 py-0.5 text-xs font-normal text-gray-600 dark:bg-gray-800 dark:text-gray-300">{$label}</span>
        HTML;
    }

    private function ancestors(Page $page): string
    {
        if (! $page->relationLoaded('ancestors')) {
            $page->loadMissing('ancestors');
        }

        if ($page->ancestors->isEmpty()) {
            return '';
        }

        $ancestors = $page->ancestors
            ->pluck('name')
            ->map(fn (string $name): string => e($name))
            ->join(' &raquo; ');

        return <<<HTML
            <div class="truncate text-xs text-gray-500 dark:text-gray-400">{$ancestors}</div>
        HTML;
    }

    /**
     * Only what is wrong with the page: a healthy row shows no chip at all. A deleted page's address and
     * title are deleted with it and come back with it, so they are not missing.
     */
    private function health(Page $page): string
    {
        if ($page->trashed()) {
            return '';
        }

        return collect([
            $this->missingExtension($page),
            $this->urlWarning($page),
            $this->hasTitle($page) ? null : $this->warningChip((string) __('capell-admin::table.page_health_missing_title')),
            $this->pageLayout($page) instanceof Layout ? null : $this->warningChip((string) __('capell-admin::table.page_health_missing_layout')),
        ])
            ->filter()
            ->implode('');
    }

    /** The extension that shows this kind of page is off or gone, so visitors get "not found". */
    private function missingExtension(Page $page): ?string
    {
        $page->loadMissing('blueprint');
        $pageKinds = resolve(PageKinds::class);
        $component = $pageKinds->missingComponent($page);

        if ($component === null) {
            return null;
        }

        $extension = $pageKinds->extensionOf($component);

        return $this->warningChip(
            $extension === null
                ? (string) __('capell-admin::table.page_health_needs_an_extension')
                : (string) __('capell-admin::table.page_health_needs_extension', ['extension' => $extension]),
            (string) __('capell-admin::table.page_health_needs_extension_tooltip'),
        );
    }

    private function urlWarning(Page $page): ?string
    {
        $availability = ResolvePageAvailabilityStateAction::run($page)->state();

        if (! $availability instanceof RecordStateData) {
            return null;
        }

        return $this->warningChip($availability->shortLabel ?? $availability->label, $availability->description);
    }

    private function hasTitle(Page $page): bool
    {
        // `title` keeps a translation the table loaded for its language filter and
        // otherwise reads the site's default language, never an arbitrary row.
        $title = $page->title;

        return is_string($title) && filled($title);
    }

    private function warningChip(string $label, ?string $tooltip = null): string
    {
        $tooltip = e($tooltip ?? $label);
        $label = e($label);

        return <<<HTML
            <span class="rounded-md bg-warning-50 px-1.5 py-0.5 text-warning-700 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300 dark:ring-warning-400/20" x-tooltip.raw="{$tooltip}" data-page-summary-health="true">{$label}</span>
        HTML;
    }

    private function pageUrl(Page $page): ?PageUrl
    {
        if (! $page->relationLoaded('pageUrl')) {
            $page->loadMissing('pageUrl.siteDomain');
        }

        $pageUrl = $page->getRelationValue('pageUrl');

        return $pageUrl instanceof PageUrl ? $pageUrl : null;
    }

    private function pageLayout(Page $page): ?Layout
    {
        if (! $page->relationLoaded('layout')) {
            $page->loadMissing('layout');
        }

        $layout = $page->getRelation('layout');

        return $layout instanceof Layout ? $layout : null;
    }

    private function fullUrl(PageUrl $pageUrl): ?string
    {
        $fullUrl = PageUrlPresenter::fullUrl($pageUrl);

        return is_string($fullUrl) ? e($fullUrl) : null;
    }
}
