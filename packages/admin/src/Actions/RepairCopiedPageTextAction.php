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

    /** What a copy holds once it was saved while it still showed code. */
    public const string LOST_TEXT = 'doc';

    private const int AT_ONCE = 100;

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
            ->where(static fn ($query) => $query->where('content', 'like', '%"doc"%')->orWhere('content', self::LOST_TEXT))
            ->select(['id', 'translatable_id', 'content'])
            ->chunkById(self::AT_ONCE, function (iterable $rows) use ($connection, $table, &$repaired, &$lost, &$failed): void {
                foreach ($rows as $row) {
                    if ($row->content === self::LOST_TEXT) {
                        $lost[] = (int) $row->id;

                        continue;
                    }

                    try {
                        $text = $this->textOf((string) $row->content);

                        if ($text !== false && $this->replace($connection, $table, (int) $row->id, (int) $row->translatable_id, (string) $row->content, $text)) {
                            $repaired[] = (int) $row->translatable_id;
                        }
                    } catch (Throwable $throwable) {
                        // One text that cannot be repaired stops neither the others nor the update.
                        report($throwable);
                        $failed[] = (int) $row->id;
                    }
                }
            });

        if ($lost !== [] || $failed !== []) {
            UpgradeLogEntry::query()->updateOrCreate(
                ['type' => 'content_repair', 'key' => self::LEFT_KEY],
                ['package' => 'capell-app/admin', 'status' => UpgradeStepStatus::Success->value, 'ran_at' => now(), 'meta' => ['lost' => $lost, 'failed' => $failed]],
            );
        }

        if ($repaired !== []) {
            $connection->afterCommit(fn () => $this->clearStoredPages($repaired));
        }

        return ['repaired' => count($repaired), 'lost' => $lost, 'failed' => $failed];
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

        foreach ($blocks as $key => $block) {
            // A block of a package may keep a document of its own on purpose; in a saved list only text blocks are certain.
            if (! $fromEditor && $block['type'] !== 'content') {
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

    /** @param  array<string, mixed>  $document */
    private function html(array $document): ?string
    {
        $html = StoredHtmlDocument::toStoredHtml($document);

        throw_if($html === null, RuntimeException::class, "The editor cannot hold all of a copied page's text, so it was left as it is.");

        // An empty text box saves nothing.
        return $html === '<p></p>' ? null : $html;
    }

    private function replace(ConnectionInterface $connection, string $table, int $id, int $pageId, string $old, ?string $new): bool
    {
        return $connection->transaction(function () use ($connection, $table, $id, $pageId, $old, $new): bool {
            // Not if somebody has saved the text in the meantime.
            if ($connection->table($table)->where('id', $id)->where('content', $old)->update(['content' => $new]) !== 1) {
                return false;
            }

            UpgradeLogEntry::query()->create([
                'type' => 'content_repair',
                'key' => self::LOG_KEY,
                'package' => 'capell-app/admin',
                'status' => UpgradeStepStatus::Success->value,
                'ran_at' => now(),
                'meta' => ['translation_id' => $id, 'page_id' => $pageId, 'content' => $old],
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
