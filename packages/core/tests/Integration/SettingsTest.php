<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('stores the image settings of a new site in the database', function (): void {
    expect(DB::table('settings')->where('group', 'core')->pluck('name')->all())->toContain(
        'default_image_source',
        'allowed_image_sources',
        'allowed_remote_image_domains',
        'allow_relative_image_urls',
    );
});
