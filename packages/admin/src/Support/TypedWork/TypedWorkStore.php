<?php

declare(strict_types=1);

namespace Capell\Admin\Support\TypedWork;

use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What one person typed on a form and has not saved, in the same table as the kept words of a page. Only rows of that
 * person are ever looked for. Whoever calls this has checked that they may still change the record.
 */
final readonly class TypedWorkStore
{
    /** Each open tab has a row of its own, so two tabs do not replace each other's words. */
    private const string CONTEXT = 'typed-work:';

    private function __construct(private Authenticatable $person, private string $type, private int $key) {}

    /** @param  Model|class-string<Model>  $record  the record, or its class for one that is being made */
    public static function for(Authenticatable $person, Model|string $record): self
    {
        return $record instanceof Model
            ? new self($person, $record->getMorphClass(), (int) $record->getKey())
            : new self($person, (new $record)->getMorphClass(), 0);
    }

    /** @param  array<string, mixed>  $payload */
    public function keep(string $tab, ?int $siteId, string $locale, array $payload): bool
    {
        // A record that is shared by every site has none. Its words are then kept with the first site of this person.
        $site = SiteAccess::forActor($this->person)->site($siteId);

        if (! $site instanceof Site) {
            return false;
        }

        $now = CarbonImmutable::now('UTC');

        $this->all()->updateOrCreate(['context' => self::CONTEXT . $tab], [
            'user_id' => $this->person->getAuthIdentifier(),
            'record_type' => $this->type,
            'record_id' => $this->key,
            'site_id' => $site->getKey(),
            'locale' => $locale,
            'payload' => $payload,
            'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            'revision' => (string) Str::uuid(),
            'saved_at' => $now,
            'expires_at' => $now->addMinutes(SaveEditorScratchDraftAction::KEPT_TTL_MINUTES),
        ]);

        return true;
    }

    /** The newest work of another visit. */
    public function leftBehind(string $tab): ?EditorScratchDraft
    {
        return $this->all()
            ->where('context', '!=', self::CONTEXT . $tab)
            ->where('expires_at', '>', CarbonImmutable::now('UTC'))
            ->latest('saved_at')->latest('id')
            ->first();
    }

    /** That work is typed in this tab from now on. */
    public function takeOver(EditorScratchDraft $work, string $tab): void
    {
        $this->forget($tab);
        $work->update(['context' => self::CONTEXT . $tab]);
    }

    public function forget(string $tab): void
    {
        $this->all()->where('context', self::CONTEXT . $tab)->delete();
    }

    public function discard(int $id, string $revision): bool
    {
        return $this->all()->whereKey($id)->where('revision', $revision)->delete() === 1;
    }

    /** @return Builder<EditorScratchDraft> */
    private function all(): Builder
    {
        return SiteAccess::forActor($this->person)->query(EditorScratchDraft::class)
            ->where('user_id', $this->person->getAuthIdentifier())
            ->where('record_type', $this->type)
            ->where('record_id', $this->key)
            ->where('context', 'like', self::CONTEXT . '%');
    }
}
