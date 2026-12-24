<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;

/** What the page form reopens with: the page's shared draft, or somebody's own words where changes need a review. */
final readonly class KeptPageForm
{
    /**
     * In every form that is stored since pages have one draft, whose list of files this server made: the tab it came
     * from. Older words are marked once they were looked at, so they are not taken for the page's draft a second time.
     */
    public const string MADE_HERE_KEY = '_capell_made_in';

    public const string MADE_BEFORE = 'before';

    /** Stored with a form: the admin language it was written in, because words of one's own are found by it. */
    public const string LOCALE_KEY = '_capell_admin_locale';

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
