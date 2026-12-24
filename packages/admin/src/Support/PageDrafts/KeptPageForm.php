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
     * @param  array<string, mixed>  $payload
     * @param  string|null  $revision  of somebody's own words; the shared draft has one revision for all its parts
     */
    private function __construct(public array $payload, public ?CarbonImmutable $savedAt, public ?string $revision, public bool $isShared) {}

    public static function shared(?PageDraft $draft): ?self
    {
        /** @var array<string, mixed>|null $form */
        $form = $draft?->part(PageFormDraftPart::KEY);

        return $form === null ? null : new self($form, $draft?->saved_at, null, true);
    }

    public static function own(?EditorScratchDraft $draft): ?self
    {
        return $draft instanceof EditorScratchDraft && is_array($draft->payload)
            // Autosaves keep their time in UTC, whatever the site's own time zone is.
            ? new self($draft->payload, CarbonImmutable::parse((string) $draft->getRawOriginal('saved_at'), 'UTC'), $draft->revision, false)
            : null;
    }
}
