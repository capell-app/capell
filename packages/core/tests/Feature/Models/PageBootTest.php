<?php

declare(strict_types=1);

use Capell\Core\Models\Page;

it('boots the page model without recursively booting itself', function (): void {
    expect(Page::query()->exists())->toBeFalse();

    $page = Page::factory()->createOne();
    Page::factory()->createOne()->delete();

    expect(Page::query()->pluck('id')->all())->toBe([$page->id]);
});
