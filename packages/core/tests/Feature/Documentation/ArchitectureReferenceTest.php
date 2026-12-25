<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

it('lists only tables and columns that exist in the architecture reference for AI agents', function (): void {
    $reference = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/boost/skills/capell/references/architecture.md');

    preg_match('/^### Primary Tables.*?(?=^### )/ms', $reference, $section);
    preg_match_all('/^\| `(\w+)` *\|[^|]*\|([^|]*)\|$/m', $section[0] ?? '', $rows, PREG_SET_ORDER);

    expect($rows)->not->toBeEmpty();

    foreach ($rows as [, $table, $cells]) {
        preg_match_all('/`(\w+)`/', $cells, $columns);

        expect(array_values(array_diff($columns[1], Schema::getColumnListing($table))))->toBe([], $table . ' does not have these columns');
    }
});
