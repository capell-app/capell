<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Workbench\App\Http\Middleware\RequireScreenshotAdmin;
use Workbench\App\Support\ActionScreenshotFixture;
use Workbench\App\Support\CustomPageFieldsFixture;
use Workbench\App\Support\InvitationScreenshotFixture;
use Workbench\App\Support\LoginLinkScreenshotFixture;
use Workbench\App\Support\MarketplaceFixture;
use Workbench\App\Support\PageBuildingBlocksFixture;
use Workbench\App\Support\PageHistoryFixture;
use Workbench\App\Support\RecordStateScreenshotFixture;
use Workbench\App\Support\ScreenshotTranslationTabs;

// The shared runner verifies the same authenticated web session immediately
// before recording every admin screenshot. Keep this workbench-only endpoint
// read-only and fail closed for guests.
Route::get('/_capell/screenshots/auth-probe', static function (Request $request): JsonResponse {
    $actor = $request->user();

    abort_unless($actor instanceof Authenticatable && $actor instanceof Model, 401);

    $email = $actor->getAttribute('email');
    abort_unless(is_string($email) && $email !== '', 401);

    return response()->json([
        'authenticated' => true,
        'email' => $email,
    ])->header('Cache-Control', 'no-store, private');
})->middleware('web');

Route::get('/screenshot-fixtures/page-building-blocks-editor', static fn (): RedirectResponse => redirect()->to(PageBuildingBlocksFixture::editUrl()))
    ->middleware('web');

Route::get('/screenshot-fixtures/page-history', static fn (): RedirectResponse => redirect()->to(PageHistoryFixture::editUrl()))
    ->middleware('web');

// These list aliases exercise authenticated fixture redirects in regression tests.
// Capture manifests use the canonical Filament list URLs after pre-capture seeding.
Route::get('/screenshot-fixtures/record-states/pages', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::pagesUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/layouts', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::layoutsUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/page-editor', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::pageEditUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

// Stores the translation tab orientation for this session, then opens the page
// editor so the translations repeater renders in that layout.
Route::get('/screenshot-fixtures/translation-tabs/{orientation}', static function (Request $request, string $orientation): RedirectResponse {
    abort_unless(in_array($orientation, ['horizontal', 'vertical'], true), 404);

    $request->session()->put(ScreenshotTranslationTabs::SESSION_KEY, $orientation);

    return redirect()->to(ScreenshotTranslationTabs::pageEditUrl());
})->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/media', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::mediaListUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/media-editor', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::mediaEditUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/video-editor', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::videoEditUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/record-states/site-editor', static fn (): RedirectResponse => redirect()->to(RecordStateScreenshotFixture::siteEditUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/api/v1/marketplace-fixtures/seo-suite/{image}.png', static fn (string $image): BinaryFileResponse => response()->file(MarketplaceFixture::imagePath($image . '.png')))
    ->where('image', '[0-9]+');

Route::get('/screenshot-fixtures/actions/parent', static fn (): RedirectResponse => redirect()->to(ActionScreenshotFixture::parentHintUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/actions/site', static fn (): RedirectResponse => redirect()->to(ActionScreenshotFixture::createUrl()))
    ->middleware(['web', RequireScreenshotAdmin::class]);

Route::get('/screenshot-fixtures/custom-page-fields/{scenario}', static fn (string $scenario): RedirectResponse => redirect()->to(CustomPageFieldsFixture::editUrl($scenario)))
    ->where('scenario', 'editor|validation|reopened|public')
    ->middleware(['web', RequireScreenshotAdmin::class]);

// Guests only: the accept page redirects a signed-in admin, so this fixture is captured through the anonymous frontend surface.
Route::get('/screenshot-fixtures/actions/accept-invitation', static fn (): RedirectResponse => redirect()->to(InvitationScreenshotFixture::acceptUrl()))
    ->middleware('web');

// Guests only, like the invitation page. The link it opens was never issued, so it shows the used-link state and signs nobody in.
Route::get('/screenshot-fixtures/actions/used-sign-in-link', static fn (): RedirectResponse => redirect()->to(LoginLinkScreenshotFixture::usedLinkUrl()))
    ->middleware('web');
