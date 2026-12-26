<?php

declare(strict_types=1);

namespace Capell\Marketplace\Http\Controllers;

use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingProgress;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Asked by the Upgrade page every few seconds. Not a Livewire call, which shows a broken answer as an error window. */
final class UpdateEverythingProgressController
{
    public function __invoke(Request $request, UpdateEverythingStore $store, UpdateEverythingProgress $progress): JsonResponse
    {
        UpdateEverythingRight::assert($request->user());

        return new JsonResponse($progress->describe($store->read()), headers: ['Cache-Control' => 'no-store']);
    }
}
