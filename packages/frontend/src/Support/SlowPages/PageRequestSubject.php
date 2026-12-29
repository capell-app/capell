<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\SlowPages;

use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Diagnostics\RequestSubjectData;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Models\PageUrl;
use Capell\Frontend\Support\Routing\PageRoute;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Http\Request;
use Override;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names a page of the site by its own name and its own address. The address the visitor used may say more, such as
 * what follows a page that answers everything below it, and is never used.
 */
final readonly class PageRequestSubject implements NamesRequestSubject
{
    public function __construct(private FrontendState $state) {}

    #[Override]
    public function subject(Request $request, Response $response): ?RequestSubjectData
    {
        $page = $this->state->page();

        if (! $page instanceof Pageable || ! $response->isSuccessful() || $this->state->isError() || ! PageRoute::answers($request)) {
            return null;
        }

        $url = $page->relationLoaded('pageUrl') ? $page->getRelation('pageUrl') : null;

        return new RequestSubjectData(
            kind: SlowPageKind::Visitor,
            name: 'page:' . $page->getMorphClass() . ':' . $page->getKey(),
            label: $page->name,
            link: $url instanceof PageUrl ? rescue(static fn (): string => $url->fullUrl(), null, false) : null,
            siteId: $this->state->site()?->getKey() ?? $page->site_id,
            isUpdate: ! $request->isMethodSafe(),
        );
    }
}
