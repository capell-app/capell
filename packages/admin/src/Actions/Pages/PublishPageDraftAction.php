<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Core\Actions\PageDrafts\LockPageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts everything in a page's draft live, or nothing. The page as it was and as it is now are both in its history,
 * so somebody can go back. The page form and every other editor of the page publish through here.
 */
final class PublishPageDraftAction
{
    use AsFake;
    use AsObject;

    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly PageDraftParts $parts,
        private readonly PageRevisionBatch $versions,
        private readonly EventSourcedRegistry $registry,
        private readonly RollbackService $history,
    ) {}

    /**
     * @param  list<string>  $accepted  the keys of changes on the live page that this person saw and chose to replace
     * @param  array<string, Closure(): void>  $openParts  parts whose editor is open in this request, has checked them and writes them itself
     * @param  bool  $makesVisible  false writes the draft to a page that nobody sees yet and leaves its dates alone
     *
     * @throws AuthorizationException when this person may not publish the page, or something the draft changes with it
     * @throws PageDraftSavedMeanwhileException when it is not the draft this person saw
     * @throws PageDraftNotPublishedException with what somebody changed on the live page since
     */
    public function handle(
        Model $record,
        User $actor,
        ?string $openedRevision,
        array $accepted = [],
        array $openParts = [],
        bool $makesVisible = true,
    ): void {
        DB::transaction(fn () => ConcurrencyErrors::whileTriedAgain(function () use ($record, $actor, $openedRevision, $accepted, $openParts, $makesVisible): void {
            [$stored, $draft] = LockPageDraftAction::run($record, $actor, $openedRevision);

            if ($makesVisible && ! PageReviewGuard::mayPublish($actor, $stored)) {
                throw new AuthorizationException((string) __('capell-admin::message.publish_not_allowed'));
            }

            $writes = [...$openParts, ...$this->writes($stored, array_diff_key($draft->parts ?? [], $openParts), $actor, $accepted)];
            $draft ??= new PageDraft(['parts' => []]);

            $this->parts->whilePublishing($draft, fn () => $this->versions->run(function () use ($stored, $draft, $actor, $writes, $makesVisible): void {
                $this->keepVersionToGoBackTo($stored);

                foreach ($writes as $write) {
                    $write();
                }

                if ($makesVisible) {
                    $this->makeVisible($stored->refresh(), $actor);
                }

                $this->recordPublishedVersion($stored, $draft);

                if ($draft->exists) {
                    $draft->delete();
                }
            }));
        }), self::ATTEMPTS);
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $parts
     * @param  list<string>  $accepted
     * @return array<string, Closure(): void>
     */
    private function writes(Model $stored, array $parts, User $actor, array $accepted): array
    {
        $known = $this->parts->all();
        $changedSince = [];
        $writes = [];

        foreach ($parts as $key => $part) {
            // Leaving it out would publish half a draft and lose the rest.
            throw_unless(($known[$key] ?? null) instanceof PageDraftPart, PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.extension_missing'));

            foreach ($known[$key]->changedSince($stored, $part) as $change => $name) {
                $changedSince[$key . ':' . $change] = $name;
            }

            $writes[$key] = static fn () => $known[$key]->publish($stored, $part, $actor);
        }

        $changedSince = array_diff_key($changedSince, array_flip($accepted));

        throw_if($changedSince !== [], PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.changed_since'), $changedSince);

        return $writes;
    }

    private function makeVisible(Model $stored, User $actor): void
    {
        if (! $stored instanceof Publishable || $stored->publishVisibilityState() === PublishVisibilityStateEnum::published) {
            return;
        }

        PublishRecordAction::run($stored, $actor);

        // What counts is whether visitors see it now, not what the transition says it did.
        throw_unless(
            $stored->refresh()->publishVisibilityState() === PublishVisibilityStateEnum::published,
            PageDraftNotPublishedException::class,
            (string) __('capell-admin::page_drafts.not_ready'),
        );
    }

    /** The live page may hold something its last version does not, such as a layout that versions did not keep before. */
    private function keepVersionToGoBackTo(Model $stored): void
    {
        if (! $stored instanceof EventSourced || ! $this->registry->isRegistered($stored)) {
            return;
        }

        $version = $this->history->currentVersion($stored->aggregateUuid());

        if ($version > 0) {
            // Some databases hold the keys of a version in an order of their own, which is no change to the page.
            $last = $this->withSortedKeys($this->history->targetStateAt($stored->aggregateUuid(), $version));
            $now = $this->withSortedKeys($this->registry->serializerFor($stored)->capture($stored));

            if (array_filter(array_diff_key($now, $last)) === [] && $this->history->diffStates($now, $last) === []) {
                return;
            }
        }

        RecordPageVersionAction::run($stored, PageVersionSource::Edit);
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    private function withSortedKeys(array $state): array
    {
        if (! array_is_list($state)) {
            ksort($state);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? $this->withSortedKeys($value) : $value, $state);
    }

    /** One version, of the page as it is when every part is written, whatever the parts recorded themselves. */
    private function recordPublishedVersion(Model $stored, PageDraft $draft): void
    {
        if (! $stored instanceof EventSourced || ! $this->registry->isRegistered($stored)) {
            return;
        }

        $this->versions->defer($stored::class . ':' . $stored->getKey(), fn (): mixed => $this->parts->whilePublishing(
            $draft,
            static fn (): mixed => RecordPageVersionAction::run(
                $stored->refresh(),
                $stored instanceof Publishable && $stored->publishVisibilityState() === PublishVisibilityStateEnum::published ? PageVersionSource::Publish : PageVersionSource::Edit,
            ),
        ));
    }
}
