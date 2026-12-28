<?php

declare(strict_types=1);

use Capell\Core\Actions\ConfigureMailMarkdownComponentsAction;
use Capell\Core\Actions\ConfigureMailMarkdownLogoAction;
use Capell\Core\Database\Factories\MediaFactory;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Site;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['mail.markdown.logo' => null]);
});

it('configures the markdown mail logo from the default site logo when enabled', function (): void {
    $site = Site::factory()->default()->create([
        'meta' => [
            'mail' => [
                'use_site_logo' => true,
            ],
        ],
    ]);

    $media = MediaFactory::new([
        'model_type' => resolve(Site::class)->getMorphClass(),
        'model_id' => $site->id,
        'collection_name' => MediaCollectionEnum::Logo,
    ])->createOne();

    ConfigureMailMarkdownLogoAction::run();

    expect(config('mail.markdown.logo'))->toBe($media->getFullUrl());
});

it('does not configure the markdown mail logo when the site setting is disabled', function (): void {
    $site = Site::factory()->default()->create([
        'meta' => [
            'mail' => [
                'use_site_logo' => false,
            ],
        ],
    ]);

    MediaFactory::new([
        'model_type' => resolve(Site::class)->getMorphClass(),
        'model_id' => $site->id,
        'collection_name' => MediaCollectionEnum::Logo,
    ])->createOne();

    ConfigureMailMarkdownLogoAction::run();

    expect(config('mail.markdown.logo'))->toBeNull();
});

it('does not override an explicitly configured markdown mail logo', function (): void {
    config(['mail.markdown.logo' => 'https://cdn.example.test/logo.png']);

    $site = Site::factory()->default()->create([
        'meta' => [
            'mail' => [
                'use_site_logo' => true,
            ],
        ],
    ]);

    MediaFactory::new([
        'model_type' => resolve(Site::class)->getMorphClass(),
        'model_id' => $site->id,
        'collection_name' => MediaCollectionEnum::Logo,
    ])->createOne();

    ConfigureMailMarkdownLogoAction::run();

    expect(config('mail.markdown.logo'))->toBe('https://cdn.example.test/logo.png');
});

it('shows the configured logo in mail when the host has no markdown component paths', function (): void {
    config(['mail.markdown.paths' => [], 'mail.markdown.logo' => 'https://cdn.example.test/logo.png']);
    ConfigureMailMarkdownComponentsAction::run();
    app()->forgetInstance(Markdown::class);

    expect((string) new MailMessage()->line('Hello')->render())->toContain('src="https://cdn.example.test/logo.png"');
});

it('shows the logo over a published host header and keeps the other host mail components', function (): void {
    $views = sys_get_temp_dir() . '/capell-host-mail-' . Str::random(8);
    File::ensureDirectoryExists($views . '/html');
    File::put($views . '/html/header.blade.php', '<tr><td>Our own header</td></tr>');
    File::put($views . '/html/footer.blade.php', '<tr><td>Our own footer</td></tr>');
    config(['mail.markdown.paths' => [$views], 'mail.markdown.logo' => 'https://cdn.example.test/logo.png']);
    ConfigureMailMarkdownComponentsAction::run();
    app()->forgetInstance(Markdown::class);

    try {
        expect((string) new MailMessage()->line('Hello')->render())
            ->toContain('src="https://cdn.example.test/logo.png"')
            ->toContain('Our own footer')
            ->not->toContain('Our own header');
    } finally {
        File::deleteDirectory($views);
        app()->forgetInstance(Markdown::class);
    }
});

it('keeps the mail layout an application made its own', function (): void {
    $views = sys_get_temp_dir() . '/capell-host-mail-' . Str::random(8);
    File::ensureDirectoryExists($views . '/html');
    File::put($views . '/html/layout.blade.php', '<html><body><p>Our own layout</p>{!! $header ?? "" !!}{!! $slot !!}</body></html>');
    config(['mail.markdown.paths' => [$views]]);
    ConfigureMailMarkdownComponentsAction::run();
    app()->forgetInstance(Markdown::class);

    try {
        expect((string) new MailMessage()->line('Your order is on its way.')->render())->toContain('Our own layout')->toContain('Your order is on its way.');
    } finally {
        File::deleteDirectory($views);
        app()->forgetInstance(Markdown::class);
    }
});

it('names the site once and readably in the description of the logo', function (): void {
    config(['app.name' => "Tom & Jerry's <b>", 'mail.markdown.logo' => 'https://cdn.example.test/logo.png']);

    $html = html_entity_decode((string) new MailMessage()->line('Hello')->render(), ENT_QUOTES);

    expect($html)->toContain('alt="Tom & Jerry\'s <b> Logo"');
});
