<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Where the signed-in person edits this page: a package's editor when one is offered for it,
 * otherwise the form editor. Call it only for a page the person may edit.
 */
final class ResolvePageEditorProviderAction
{
    use AsFake;
    use AsObject;

    /** @return array{url: ?string, edited: bool} */
    public function handle(Page $page): array
    {
        foreach (app()->tagged(PageEditorProvider::TAG) as $provider) {
            if (! $provider instanceof PageEditorProvider) {
                continue;
            }

            $url = $provider->urlFor($page);
            if ($url !== null) {
                return ['url' => $url, 'edited' => $provider->editedByPerson($page)];
            }
        }

        return ['url' => GetEditPageResourceUrlAction::run($page), 'edited' => false];
    }
}
