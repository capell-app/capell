<?php

declare(strict_types=1);

/**
 * Which of the pages a site's HTML cache tracks have a stored copy on disk, for
 * scripts/upgrade-path.sh.
 *
 * Usage: stored-pages.php <app directory> <stored-pages.json>
 *
 * The cache records the models behind every page it renders, including pages it then refuses to
 * store. Only the installed application knows where a page's copy is kept, so this boots it and
 * asks. Writes the JSON list of tracked addresses that have a copy, whether of the page or of its
 * 404. A site without the HTML cache package gets an empty list.
 */

use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

if (count($argv) !== 3) {
    throw new InvalidArgumentException('Usage: stored-pages.php <app directory> <stored-pages.json>');
}

require $argv[1] . '/vendor/autoload.php';

$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$stored = [];

if (class_exists(CachedModelUrl::class) && Schema::hasTable((new CachedModelUrl)->getTable())) {
    $paths = $app->make(HtmlCachePathResolver::class);
    $disk = Storage::disk('page_cache');

    foreach (CachedModelUrl::query()->with('siteDomain')->get()->unique('url') as $page) {
        $hasCopy = $disk->exists($paths->pathForRequestUrl($page->url, $page->siteDomain))
            || $disk->exists($paths->pathForRequestUrl($page->url, $page->siteDomain, error: true));

        if ($hasCopy) {
            $stored[] = $page->url;
        }
    }
}

sort($stored);
file_put_contents($argv[2], json_encode($stored, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
printf("%d tracked page(s) have a stored copy\n", count($stored));
