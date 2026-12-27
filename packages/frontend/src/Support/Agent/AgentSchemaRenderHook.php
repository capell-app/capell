<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Agent;

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Frontend\Contracts\FrontendContextReader;

/** Exposes hydrated data through the hook shared by replaceable theme shells. */
final class AgentSchemaRenderHook implements RenderHookExtensionInterface
{
    public function render(RenderHookContext $context): string
    {
        // The hook is made once per process, the context once per page, so the context is asked for here.
        $data = resolve(FrontendContextReader::class)->renderPayload()->publicPageRenderData?->extensionData('agent');
        if ($data === null) {
            return '';
        }

        $values = (array) $data;

        return view('capell::partials.agent-data', [
            'graph' => $values['graph'] ?? null,
            'manifest' => $values['manifest'] ?? null,
        ])->render();
    }
}
