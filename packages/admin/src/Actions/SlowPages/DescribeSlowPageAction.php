<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\SlowPages;

use Capell\Admin\Data\Diagnostics\SlowPageRowData;
use Capell\Core\Data\Diagnostics\SlowPageData;
use Capell\Core\Enums\Diagnostics\NotStoredReason;
use Capell\Core\Enums\Diagnostics\SlowPageCause;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Support\SlowPages\RouteRequestSubject;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** Puts what was measured of one slow page into plain words: what it is, how slow, the likely cause and what to do. */
final class DescribeSlowPageAction
{
    use AsFake;
    use AsObject;

    public function handle(SlowPageData $page): SlowPageRowData
    {
        $title = $this->title($page);

        return new SlowPageRowData(
            key: $page->key,
            title: $page->isUpdate && ! str_starts_with($page->name, RouteRequestSubject::COMPONENT)
                ? (string) __('capell-admin::slow_pages.update_of', ['page' => $title])
                : $title,
            summary: trans_choice('capell-admin::slow_pages.summary', $page->times, [
                'usual' => SlowPageData::seconds($page->usualMilliseconds),
                'worst' => SlowPageData::seconds($page->worstMilliseconds),
                'count' => $page->times,
            ]),
            causes: $this->causes($page),
            advice: $this->advice($page),
            url: $this->url($page),
            details: $this->details($page),
        );
    }

    private function title(SlowPageData $page): string
    {
        if (str_starts_with($page->name, RouteRequestSubject::COMPONENT)) {
            return (string) __('capell-admin::slow_pages.component', ['name' => Str::after($page->name, RouteRequestSubject::COMPONENT)]);
        }

        return match (true) {
            $page->name === RouteRequestSubject::NOT_FOUND => (string) __('capell-admin::slow_pages.not_found'),
            in_array($page->name, [RouteRequestSubject::WITHOUT_ROUTE, 'capell-frontend.page', 'capell-frontend.home'], true) => (string) __('capell-admin::slow_pages.without_page'),
            $page->kind === SlowPageKind::Admin => $this->screenTitle($page) ?? $page->label ?? $page->name,
            default => $page->label ?? $page->name,
        };
    }

    private function screenTitle(SlowPageData $page): ?string
    {
        $screen = $this->screen($page);

        try {
            if (is_subclass_of($screen, ResourcePage::class)) {
                $resource = $screen::getResource();
                $words = ['one' => $resource::getModelLabel(), 'many' => $resource::getPluralModelLabel()];

                return match (Str::afterLast($page->name, '.')) {
                    'index' => (string) __('capell-admin::slow_pages.list_of', $words),
                    'create' => (string) __('capell-admin::slow_pages.create_of', $words),
                    'edit' => (string) __('capell-admin::slow_pages.edit_of', $words),
                    default => Str::ucfirst($words['many']) . ': ' . Str::headline(Str::afterLast($page->name, '.')),
                };
            }

            $label = is_subclass_of($screen, Page::class) ? $screen::getNavigationLabel() : null;

            return $label instanceof Htmlable ? strip_tags($label->toHtml()) : $label;
        } catch (Throwable) {
            // A screen of an extension that was removed since, or one that cannot name itself.
            return null;
        }
    }

    /** The class of the screen, or nothing where the route has none or it was removed since. */
    private function screen(SlowPageData $page): string
    {
        $class = $this->route($page)?->getControllerClass();

        return is_string($class) && class_exists($class) ? $class : '';
    }

    private function route(SlowPageData $page): ?Route
    {
        return Routes::getRoutes()->getByName($page->name);
    }

    /** @return list<string> */
    private function causes(SlowPageData $page): array
    {
        $measured = [
            'queries' => $page->queries,
            'repeats' => $page->repeats,
            'database' => SlowPageData::seconds($page->databaseMilliseconds),
            'usual' => SlowPageData::seconds($page->usualMilliseconds),
        ];

        return array_values(array_filter([
            match ($page->cause()) {
                SlowPageCause::RepeatedQuery => (string) __('capell-admin::slow_pages.causes.repeated_query', $measured),
                SlowPageCause::Database => (string) __('capell-admin::slow_pages.causes.database', $measured),
                SlowPageCause::ManyQueries => (string) __('capell-admin::slow_pages.causes.many_queries', $measured),
                SlowPageCause::Building => (string) __('capell-admin::slow_pages.causes.building'),
                SlowPageCause::NotStored => null,
            },
            match ($page->notStored) {
                NotStoredReason::SetsCookie => (string) __('capell-admin::slow_pages.not_stored.sets_cookie'),
                NotStoredReason::MarkedPrivate => (string) __('capell-admin::slow_pages.not_stored.marked_private'),
                NotStoredReason::SignedIn => (string) __('capell-admin::slow_pages.not_stored.signed_in'),
                NotStoredReason::Question => (string) __('capell-admin::slow_pages.not_stored.question'),
                null => null,
            },
        ]));
    }

    private function advice(SlowPageData $page): string
    {
        return match ($page->cause()) {
            SlowPageCause::RepeatedQuery => (string) __('capell-admin::slow_pages.advice.repeated_query'),
            SlowPageCause::Database => (string) __('capell-admin::slow_pages.advice.database'),
            SlowPageCause::ManyQueries => (string) __('capell-admin::slow_pages.advice.many_queries'),
            SlowPageCause::Building => (string) __('capell-admin::slow_pages.advice.building'),
            SlowPageCause::NotStored => $page->notStored === NotStoredReason::SetsCookie
                ? (string) __('capell-admin::slow_pages.advice.sets_cookie')
                : (string) __('capell-admin::slow_pages.advice.marked_private'),
        };
    }

    /** The page itself, or for a screen about one record the list it is opened from. */
    private function url(SlowPageData $page): ?string
    {
        if ($page->link !== null) {
            return Str::startsWith($page->link, ['https://', 'http://']) ? $page->link : null;
        }

        try {
            $route = $this->route($page);
            $screen = $this->screen($page);

            if (is_subclass_of($screen, ResourcePage::class)) {
                return $screen::getResource()::canAccess() ? $screen::getResource()::getUrl() : null;
            }

            if (is_subclass_of($screen, Page::class) && ! $screen::canAccess()) {
                return null;
            }

            return $route instanceof Route && $route->parameterNames() === [] && in_array('GET', $route->methods(), true)
                ? route($page->name)
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, string> */
    private function details(SlowPageData $page): array
    {
        return array_filter([
            (string) __('capell-admin::slow_pages.details.route') => $page->name,
            (string) __('capell-admin::slow_pages.details.address') => $page->link ?? $page->label,
            (string) __('capell-admin::slow_pages.details.database') => (string) __('capell-admin::slow_pages.details.database_share', [
                'database' => SlowPageData::seconds($page->databaseMilliseconds),
                'usual' => SlowPageData::seconds($page->usualMilliseconds),
                'queries' => $page->queries,
            ]),
            (string) __('capell-admin::slow_pages.details.repeated') => $page->repeatedQuery === null ? null : $page->repeats . ' × ' . $page->repeatedQuery,
            (string) __('capell-admin::slow_pages.details.memory') => round($page->peakMemory / 1048576) . ' MB',
        ], static fn (?string $value): bool => $value !== null && $value !== '');
    }
}
