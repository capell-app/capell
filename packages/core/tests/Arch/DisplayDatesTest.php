<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A place with a format of its own does not follow `capell.date_formats`, and often is not translated.
 * Labels on a chart (a day and a month, no year) and formats for programs are not meant here.
 */
it('writes every date for people with DisplayDate', function (): void {
    $packages = dirname(__DIR__, 3);
    $files = Finder::create()->files()->name('*.php')
        ->in($packages)->exclude(['vendor', 'node_modules'])->path('#^[^/]+/(src|resources/views)/#')
        ->notPath('Support/Dates/DisplayDate.php');
    $own = '/toDayDateTimeString\(|toFormattedDateString\(|(?:ormat|date|dateTime)\(\s*\'(?=[^\']*[jd])(?=[^\']*[MF])(?=[^\']*[Yy])(?![^\']*(?:\\\\G|GMT|s T))[^\']*\'/';
    $found = [];

    foreach ($files as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (preg_match($own, $line) === 1) {
                $found[] = str_replace($packages . '/', '', $file->getPathname()) . ':' . ($number + 1);
            }
        }
    }

    expect($files->count())->toBeGreaterThan(500)
        ->and($found)->toBe([]);
});
