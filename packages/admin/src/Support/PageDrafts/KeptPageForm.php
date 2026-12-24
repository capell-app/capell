<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/** What the page form reopens with: the page's shared draft, or somebody's own words where changes need a review. */
final readonly class KeptPageForm
{
    /**
     * In every form that is stored since pages have one draft, whose list of files this server made: the tab it came
     * from. Older words are marked once they were looked at, so they are not taken for the page's draft a second time.
     */
    public const string MADE_HERE_KEY = '_capell_made_in';

    public const string MADE_BEFORE = 'before';

    /** Stored with a form in the page's draft: the ids of everybody whose words are in it. */
    public const string WRITERS_KEY = '_capell_writers';

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $revision  of the form alone: the shared draft has another for all its parts together
     */
    private function __construct(public array $payload, public ?CarbonImmutable $savedAt, public ?string $revision, public bool $isShared) {}

    public static function shared(?PageDraft $draft): ?self
    {
        /** @var array<string, mixed>|null $form */
        $form = $draft?->part(PageFormDraftPart::KEY);

        return $form === null ? null : new self($form, $draft?->saved_at, hash('xxh128', (string) json_encode($form)), true);
    }

    public static function own(?EditorScratchDraft $draft): ?self
    {
        return $draft instanceof EditorScratchDraft && is_array($draft->payload)
            // Autosaves keep their time in UTC, whatever the site's own time zone is.
            ? new self($draft->payload, CarbonImmutable::parse((string) $draft->getRawOriginal('saved_at'), 'UTC'), $draft->revision, false)
            : null;
    }

    /**
     * Everybody who wrote in the form of this draft, by id, also after somebody else saved it or an account was deleted.
     *
     * @return list<string>
     */
    public static function writersOf(?PageDraft $draft): array
    {
        $writers = $draft?->part(PageFormDraftPart::KEY)[self::WRITERS_KEY] ?? null;

        // A form that came from an earlier version, or from another editor of the page, names nobody itself.
        return array_values(array_unique(array_map(strval(...), array_filter(
            is_array($writers) ? $writers : [$draft?->started_by, $draft?->saved_by],
            static fn (mixed $id): bool => is_int($id) || (is_string($id) && $id !== ''),
        ))));
    }

    /**
     * The others whose words are in this draft. Null stands for somebody whose account is gone.
     *
     * @return array<string, Authenticatable|null> by id
     */
    public static function colleaguesOf(?PageDraft $draft, int|string|null $person): array
    {
        $people = [];

        foreach (array_diff(self::writersOf($draft), [(string) $person]) as $id) {
            $people[$id] = Auth::getProvider()->retrieveById($id);
        }

        return $people;
    }

    /** @param  array<array-key, Authenticatable|null>  $people */
    public static function namesOf(array $people): string
    {
        return implode(', ', array_unique(array_map(static function (?Authenticatable $person): string {
            $name = data_get($person, 'name');

            return match (true) {
                ! $person instanceof Authenticatable => (string) __('capell-admin::page_drafts.deleted_account'),
                is_string($name) && $name !== '' => $name,
                default => (string) __('capell-admin::scratch_drafts.someone'),
            };
        }, $people)));
    }

    /** Whether its list of files can be trusted to name a colleague's file: the browser had no part in making it. */
    public function listsFilesOfEverybody(): bool
    {
        return $this->isShared || $this->tab() !== null;
    }

    /** The tab that wrote it, or null for words of an earlier version. */
    public function tab(): ?string
    {
        $tab = $this->payload[self::MADE_HERE_KEY] ?? null;

        return is_string($tab) && $tab !== self::MADE_BEFORE ? $tab : null;
    }
}
