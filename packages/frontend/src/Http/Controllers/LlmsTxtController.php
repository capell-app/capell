<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicReadProjectionHeaders;
use Capell\Frontend\Actions\GenerateLlmsTxtAction;
use Capell\Frontend\Facades\Frontend;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Serves the free baseline llms.txt and llms-full.txt for the requested site and language. */
final class LlmsTxtController
{
    public function __invoke(Request $request): Response
    {
        $site = Frontend::site();
        $language = Frontend::language();
        abort_unless($site instanceof Site && $language instanceof Language, 404);

        $content = GenerateLlmsTxtAction::run($site, $language, $request->getSchemeAndHttpHost() . $request->getBasePath(), $request->path() === 'llms-full.txt');

        return PublicReadProjectionHeaders::apply(response($content, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
        ]), $request, $content);
    }
}
