<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Theme;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Support\Install\InstalledPackageManifestDiscovery;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\StoredText;
use Capell\Core\Support\TableName;
use Capell\Core\Tests\Support\StandInPackageContent;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->morphMap = Relation::morphMap();
    config()->set('database.connections.stand_in', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    Schema::connection('stand_in')->create('noticeboards', function (Blueprint $table): void {
        $table->id();
        $table->string('ticker')->nullable();
        $table->json('tiles')->nullable();
        $table->text('door_code_token')->nullable();
    });
    CapellCore::registerModels([StandInPackageContent::class]);
    $this->page = Page::factory()->withTranslations()->create();
    $this->file = fn (string $name = 'harbour.pdf'): Media => Media::factory()->model($this->page->site)
        ->create(['collection_name' => 'uploads', 'file_name' => $name]);
});

afterEach(function (): void {
    Relation::morphMap($this->morphMap, merge: false);
    DB::purge('stand_in');
});

it('finds a link in a column nobody listed, in content only a package knows', function (string $column, Closure $value): void {
    $file = ($this->file)();
    $spare = ($this->file)();
    StandInPackageContent::query()->create([$column => $value($file->getUrl())]);

    expect(MediaLinkedInText::keysAmong([$file, $spare]))->toBe([$file->id]);
})->with([
    'a short text' => ['ticker', fn (string $url): string => $url],
    'nested blocks' => ['tiles', fn (string $url): array => [['type' => 'group', 'items' => [['type' => 'link', 'data' => ['label' => 'Map', 'url' => $url]]]]]],
    'blocks stored as text inside blocks' => ['tiles', fn (string $url): array => ['saved' => json_encode(['again' => json_encode(['url' => $url])])]],
    'words that are stored encrypted' => ['ticker', fn (string $url): string => Crypt::encryptString('See ' . $url)],
]);

it('finds a link in the settings of a theme and in a saved block', function (): void {
    [$inTheme, $inBlock, $spare] = [($this->file)(), ($this->file)(), ($this->file)()];
    Theme::factory()->create(['meta_extra' => ['footer' => ['links' => [['url' => $inTheme->getUrl()]]]]]);
    BlockTemplate::query()->create(['key' => 'notice', 'name' => 'Notice', 'blocks' => [['data' => ['url' => $inBlock->getUrl()]]]]);

    expect(MediaLinkedInText::keysAmong([$inTheme, $inBlock, $spare]))->toEqualCanonicalizing([$inTheme->id, $inBlock->id]);
});

it('reads a table that only the manifest of a package names', function (): void {
    $file = ($this->file)();
    DB::table('cache')->insert(['key' => 'stand-in', 'value' => $file->getUrl(), 'expiration' => now()->addDay()->getTimestamp()]);
    expect(MediaLinkedInText::keysAmong([$file]))->toBe([]);

    $manifests = resolve(InstalledPackageManifestDiscovery::class)->discover();
    $manifest = clone $manifests['capell-app/admin'];
    $manifest->database = ['requiredTables' => ['cache', 'a_table_not_created_yet']];
    $this->mock(InstalledPackageManifestDiscovery::class)->shouldReceive('discover')->andReturn(['vendor/noticeboard' => $manifest]);

    expect(MediaLinkedInText::keysAmong([$file]))->toBe([$file->id]);
});

it('reads every row, a part at a time and without a transaction', function (): void {
    $file = ($this->file)();
    Schema::connection('stand_in')->drop('noticeboards');
    Schema::connection('stand_in')->create('noticeboards', function (Blueprint $table): void {
        $table->string('ticker');
    });
    $rows = array_map(fn (int $row): array => ['ticker' => sprintf('Notice %04d', $row)], range(1, 120));
    DB::connection('stand_in')->table('noticeboards')->insert([...$rows, ['ticker' => $file->getUrl()]]);
    $levels = [];
    $reads = 0;
    DB::connection('stand_in')->listen(function (QueryExecuted $query) use (&$levels, &$reads): void {
        $levels[] = DB::connection('stand_in')->transactionLevel();
        $reads += preg_match('/from \W?noticeboards\b/', $query->sql) === 1 ? 1 : 0;
    });

    expect(MediaLinkedInText::keysAmong([$file]))->toBe([$file->id])
        ->and(array_unique($levels))->toBe([0])
        ->and($reads)->toBeGreaterThan(1);
});

it('leaves out tokens and logs, which hold no link anybody follows', function (): void {
    $file = ($this->file)();
    StandInPackageContent::query()->create(['door_code_token' => $file->getUrl()]);
    UpgradeLogEntry::query()->create(['type' => 'step', 'key' => 'stand-in', 'status' => 'done', 'ran_at' => now(), 'meta' => ['url' => $file->getUrl()]]);

    expect(MediaLinkedInText::keysAmong([$file]))->toBe([]);
});

it('names only tables that exist among those it leaves out', function (): void {
    $names = new ReflectionClassConstant(StoredText::class, 'TABLES_WITHOUT_LINKS')->getValue();

    expect(array_filter($names, fn (string $table): bool => ! Schema::hasTable(TableName::physical($table))))->toBe([]);
});

it('keeps every file when a table cannot be read, and names the table', function (): void {
    Exceptions::fake();
    $files = [($this->file)(), ($this->file)()];
    config()->set('database.connections.stand_in.database', '/nowhere/at/all.sqlite');
    DB::purge('stand_in');
    $unreadable = null;

    expect(MediaLinkedInText::keysAmong($files, $unreadable))->toBe([$files[0]->id, $files[1]->id])
        ->and($unreadable)->toBe('noticeboards');
    Exceptions::assertReportedCount(1);
});

it('reads on past a value that cannot be decrypted', function (): void {
    Exceptions::fake();
    [$linked, $spare] = [($this->file)(), ($this->file)()];
    StandInPackageContent::query()->create(['ticker' => 'eyJpdiI6' . base64_encode('another key')]);
    StandInPackageContent::query()->create(['ticker' => 'eyJpdiI6 ' . $linked->getUrl()]);
    $unreadable = null;

    expect(MediaLinkedInText::keysAmong([$linked, $spare], $unreadable))->toBe([$linked->id])
        ->and($unreadable)->toBeNull();
    Exceptions::assertNothingReported();
});

it('is not stopped by a package whose table does not exist', function (): void {
    Schema::connection('stand_in')->drop('noticeboards');

    expect(MediaLinkedInText::keysAmong([($this->file)()]))->toBe([]);
});

it('finds a name however it was pasted', function (string $name, Closure $text): void {
    $file = ($this->file)($name);
    $spare = ($this->file)($name);
    $readable = sprintf('/storage/%d/%s', $file->id, $name);
    $stored = $text($readable);
    is_array($stored)
        ? StandInPackageContent::query()->create(['tiles' => $stored])
        : $this->page->translations()->update(['content' => $stored]);

    expect(MediaLinkedInText::keysAmong([$file, $spare]))->toBe([$file->id]);
})->with([
    'accent' => 'été.jpg', 'accent inside' => 'café-à-la-mer.jpg', 'Cyrillic' => 'фото.jpg', 'Japanese' => '写真.jpg',
    'emoji' => '🌊-wave.jpg', 'ampersand' => 'fish&chips.jpg', 'ampersand first' => '&co.jpg', 'bracket first' => '(1).jpg', 'plain' => 'harbour.jpg',
])->with([
    'in a block' => [fn (string $address): array => [['url' => $address]]],
    'in a block, as HTML' => [fn (string $address): array => [['html' => '<a href="' . e($address) . '">Open</a>']]],
    'in words' => [fn (string $address): string => '<img src="' . e($address) . '">'],
    'encoded' => [fn (string $address): string => '<img src="' . implode('/', array_map(rawurlencode(...), explode('/', $address))) . '">'],
    'inside another address' => [fn (string $address): string => '<img src="/resize?w=200&amp;src=' . rawurlencode('https://example.test' . implode('/', array_map(rawurlencode(...), explode('/', $address)))) . '&amp;q=80">'],
    'in a style' => [fn (string $address): string => 'a{background:url(' . $address . ')}b{color:red}'],
]);

// A screen can ask about a blank record before it is saved, and a file that is not stored has no folder to look for.
it('finds no link to a file that is not stored yet', function (): void {
    expect(MediaLinkedInText::linksTo([new Media]))->toBe([])
        ->and(MediaLinkedInText::keysAmong([new Media]))->toBe([]);
});
