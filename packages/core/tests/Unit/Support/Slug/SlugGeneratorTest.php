<?php

declare(strict_types=1);

use Capell\Core\Support\Slug\SlugGenerator;
use Capell\Tests\Support\ClipboardScriptRunner;

it('generates a Laravel-compatible slug', function (): void {
    expect(SlugGenerator::slug('Crème brûlée & Coffee'))->toBe('creme-brulee-coffee');
});

it('emits a JS expression that slugifies state into the target path', function (): void {
    $js = SlugGenerator::slugifyState("\$state ?? ''", 'meta.slug');
    $set = 'const $set = (path, value) => { written[path] = value; };';

    $outcome = ClipboardScriptRunner::run($set . ' ' . $js, 'works', ['$state' => ' Crème brûlée & Coffee! ', 'written' => new stdClass]);

    expect($outcome['error'])->toBeNull()
        ->and($outcome['scope']['written'])->toBe(['meta.slug' => 'creme-brulee-coffee']);
});
