<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlDocument;
use Capell\Core\Enums\Upgrade\UpgradeStepStatus;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Support\Cache\CapellCacheManager;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Copying a page once stored the text editor's document instead of the text, so visitors read code.
 * This puts the text back where the document is still there. Only the stored text changes: not whether
 * the page is live, and no date. Each old value is kept in the upgrade log.
 *
 * A copy that was opened and saved kept only the word "doc". Nothing is guessed for those: they are
 * remembered, so that Site health can list them for the owner.
 */
class RepairCopiedPageTextAction
{
    use AsFake;
    use AsObject;

    /** The upgrade log's key for the old value of each repaired text. */
    public const string LOG_KEY = 'capell-admin.copied-page-text';

    /** The upgrade log's key for the texts that are left to the owner. */
    public const string LEFT_KEY = 'capell-admin.copied-page-text.left';

    /** What a copy holds once it was saved while it still showed code. Before 1.0.100 the editor put it in a paragraph. */
    public const array LOST_TEXTS = ['doc', '<p>doc</p>', '&lt;p&gt;doc&lt;/p&gt;'];

    /** The settings of a translation that a text editor writes: the hero text and what an empty list of results says. */
    private const array TEXTS_IN_META = ['hero', 'no_results'];

    private const int AT_ONCE = 100;

    /** Whether the stored text or settings are lost or still show code, so the owner has something to do. */
    public static function isLeft(mixed $stored, mixed $meta = null): bool
    {
        $meta = is_string($meta) ? json_decode($meta, true) : null;

        foreach (self::TEXTS_IN_META as $key) {
            if (is_array($meta) && StoredHtmlDocument::fromStored($meta[$key] ?? null) !== null) {
                return true;
            }
        }

        if (! is_string($stored)) {
            return false;
        }

        if (in_array($stored, self::LOST_TEXTS, true)) {
            return true;
        }

        if (StoredHtmlDocument::fromStored($stored) !== null) {
            return true;
        }

        return self::holdsDocument(json_decode($stored, true));
    }

    /**
     * @return array{repaired: int, lost: list<int>, failed: list<int>} The lost and failed lists hold translation ids.
     */
    public function handle(): array
    {
        $translation = new Translation;
        $connection = $translation->getConnection();
        $table = $translation->getTable();
        $types = array_values(array_unique([(new Page)->getMorphClass(), Page::class]));
        $repaired = [];
        $lost = [];
        $failed = [];

        // Read as rows, so drafts, workspace copies and pages in the bin are all included.
        $connection->table($table)
            ->whereIn('translatable_type', $types)
            ->where(static fn ($query) => $query->where('content', 'like', '%"doc"%')->orWhereIn('content', self::LOST_TEXTS)->orWhere('meta', 'like', '%"doc"%'))
            ->select(['id', 'translatable_id', 'content', 'meta'])
            ->chunkById(self::AT_ONCE, function (iterable $rows) use ($connection, $table, &$repaired, &$lost, &$failed): void {
                foreach ($rows as $row) {
                    if (in_array($row->content, self::LOST_TEXTS, true)) {
                        $lost[] = (int) $row->id;
                    }

                    try {
                        $text = $this->textOf((string) $row->content);
                        $meta = $this->metaOf((string) $row->meta);
                        $new = [...($text === false ? [] : ['content' => $text]), ...($meta === false ? [] : ['meta' => $meta])];

                        if ($new !== [] && $this->replace($connection, $table, $row, $new)) {
                            $repaired[(int) $row->id] = (int) $row->translatable_id;
                        }
                    } catch (Throwable $throwable) {
                        // One text that cannot be repaired stops neither the others nor the update.
                        report($throwable);
                        $failed[] = (int) $row->id;
                    }
                }
            });

        // Repaired texts are noted too: an older version can bring the code back.
        if ($lost !== [] || $failed !== [] || $repaired !== []) {
            $key = ['type' => 'content_repair', 'key' => self::LEFT_KEY];
            $noted = UpgradeLogEntry::query()->where($key)->first()->meta ?? [];
            $all = static fn (string $list, array $ids): array => array_values(array_unique([...(array) ($noted[$list] ?? []), ...$ids]));

            UpgradeLogEntry::query()->updateOrCreate($key, [
                'package' => 'capell-app/admin',
                'status' => UpgradeStepStatus::Success->value,
                'ran_at' => now(),
                'meta' => ['lost' => $all('lost', $lost), 'failed' => $all('failed', $failed), 'repaired' => $all('repaired', array_keys($repaired))],
            ]);
        }

        if ($repaired !== []) {
            $connection->afterCommit(fn () => $this->clearStoredPages(array_values(array_unique($repaired))));
        }

        return ['repaired' => count($repaired), 'lost' => $lost, 'failed' => $failed];
    }

    private static function holdsDocument(mixed $value): bool
    {
        return is_array($value) && (StoredHtmlDocument::fromStored($value) !== null || array_any($value, self::holdsDocument(...)));
    }

    /** The settings with the text in place of a document, or false when none holds one. */
    private function metaOf(string $stored): string|false
    {
        $meta = json_decode($stored, true);
        $found = false;

        foreach (is_array($meta) ? self::TEXTS_IN_META : [] as $key) {
            $document = is_array($meta[$key] ?? null) ? StoredHtmlDocument::fromStored($meta[$key]) : null;

            if ($document !== null) {
                $meta[$key] = $this->html($document);
                $found = true;
            }
        }

        return $found ? json_encode($meta, JSON_THROW_ON_ERROR) : false;
    }

    /** The text the stored value should be, or false when it is no stored document. */
    private function textOf(string $stored): string|false|null
    {
        $document = StoredHtmlDocument::fromStored($stored);

        if ($document !== null) {
            return $this->html($document);
        }

        return $this->blocksOf($stored);
    }

    /**
     * A page made of blocks holds the document inside a block. The copy also stored the editor's ids as
     * keys, where Save stores a list.
     */
    private function blocksOf(string $stored): string|false
    {
        $blocks = json_decode($stored, true);

        if (! is_array($blocks) || $blocks === [] || ! array_all($blocks, static fn (mixed $block): bool => is_array($block) && is_string($block['type'] ?? null) && is_array($block['data'] ?? null))) {
            return false;
        }

        $fromEditor = array_all(array_keys($blocks), static fn (int|string $key): bool => Str::isUuid((string) $key));
        $found = false;

        if ($fromEditor) {
            $blocks = $this->asSaved($blocks, $found);
        }

        foreach ($fromEditor ? [] : $blocks as $key => $block) {
            // A block of a package may keep a document of its own on purpose; in a saved list only text blocks are certain.
            if ($block['type'] !== 'content') {
                continue;
            }

            $document = is_array($block['data']['content'] ?? null) ? StoredHtmlDocument::fromStored($block['data']['content']) : null;

            if ($document !== null) {
                $blocks[$key]['data']['content'] = $this->html($document);
                $found = true;
            }
        }

        return $found ? json_encode(array_values($blocks), JSON_THROW_ON_ERROR) : false;
    }

    /**
     * The editor's state as Save stores it: the text for each document, also of the cards inside a block, and lists
     * without the editor's ids.
     *
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    private function asSaved(array $state, bool &$found): array
    {
        foreach ($state as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $document = $key === 'content' ? StoredHtmlDocument::fromStored($value) : null;
            $found = $found || $document !== null;
            $state[$key] = $document === null ? $this->asSaved($value, $found) : $this->html($document);
        }

        $isItems = $state !== [] && array_all($state, static fn (mixed $value, int|string $key): bool => is_array($value) && Str::isUuid((string) $key));

        return $isItems ? array_values($state) : $state;
    }

    /** @param  array<string, mixed>  $document */
    private function html(array $document): ?string
    {
        $html = StoredHtmlDocument::toStoredHtml($document);

        throw_if($html === null, RuntimeException::class, "The editor cannot hold all of a copied page's text, so it was left as it is.");

        // An empty text box saves nothing.
        return $html === '<p></p>' ? null : $html;
    }

    /** @param  array<string, ?string>  $new */
    private function replace(ConnectionInterface $connection, string $table, stdClass $row, array $new): bool
    {
        return $connection->transaction(function () use ($connection, $table, $row, $new): bool {
            $now = $connection->table($table)->where('id', $row->id)->lockForUpdate()->first(['content', 'meta']);

            // Not if somebody has saved the text in the meantime. Compared here: PostgreSQL cannot compare JSON.
            if ($now === null || $now->content !== $row->content || $now->meta !== $row->meta) {
                return false;
            }

            $connection->table($table)->where('id', $row->id)->update($new);

            UpgradeLogEntry::query()->create([
                'type' => 'content_repair',
                'key' => self::LOG_KEY,
                'package' => 'capell-app/admin',
                'status' => UpgradeStepStatus::Success->value,
                'ran_at' => now(),
                'meta' => ['translation_id' => (int) $row->id, 'page_id' => (int) $row->translatable_id, ...array_intersect_key((array) $row, $new)],
            ]);

            return true;
        });
    }

    /** @param  list<int>  $pageIds */
    private function clearStoredPages(array $pageIds): void
    {
        try {
            resolve(CapellCacheManager::class)->flushCache();

            $page = new Page;
            $siteIds = $page->getConnection()->table($page->getTable())->whereIn($page->getKeyName(), $pageIds)->distinct()->pluck('site_id');
            event(new FrontendSurrogateKeysInvalidated($siteIds->map(static fn (mixed $id): string => 'site-' . $id)->all()));

            if (array_key_exists('capell:html-cache:clear', Artisan::all())) {
                Artisan::call('capell:html-cache:clear');
            }
        } catch (Throwable $throwable) {
            // The update clears the caches again when it ends.
            report($throwable);
        }
    }
}
