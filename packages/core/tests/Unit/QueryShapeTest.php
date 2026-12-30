<?php

declare(strict_types=1);

use Capell\Core\Support\SlowPages\QueryShape;

it('keeps the question and drops every value in it', function (string $sql, string $kept, bool $mysql = false): void {
    $shape = QueryShape::of($sql, $mysql);

    expect($shape)->toContain($kept)
        ->and(preg_match('/secret|4711/i', $shape))->toBe(0);
})->with([
    'a text' => ["select * from people where name = 'secret'", 'from people where name'],
    'a text with a quote in it' => ["select * from people where name = 'it''s secret'", 'from people where name'],
    'a text with an escaped quote' => ["select * from people where name = 'it\\'s secret' and id = 4711", 'from people where name'],
    'a text that ends in a backslash' => ["select * from people where path = '\\' and name = 'secret'", 'select'],
    'a text that looks like a comment' => ["select * from people where a = '/*' and b = 'secret' and c = '*/'", 'from people where a'],
    'a number' => ['select * from people where id = 4711 limit 4711', 'from people where id'],
    'a list' => ['select * from people where id in (4711, 4711, 4711)', 'where id in (?)'],
    'a comment' => ['select * from people /* secret 4711 */ -- secret', 'select * from people'],
    'a cut comment' => ['select * from people /* secret', 'select'],
    'a cut text' => ["select * from people where name = 'secret", 'select'],
    'a dollar text' => ['select * from people where name = $x$secret$x$', 'from people where name'],
    'a cut dollar text' => ['select * from people where name = $x$secret', 'select'],
    'a text in double quotes on MySQL' => ['select * from `people` where name = "secret"', 'from `people` where name', true],
    'a hash comment on MySQL' => ["select * from `people` # secret\n where id = 4711", 'from `people`', true],
]);

it('keeps names with numbers in them', function (): void {
    expect(QueryShape::of('select "t1"."line2" from "t1" where "t1"."id" = ?'))->toBe('select "t1"."line2" from "t1" where "t1"."id" = ?');
});
