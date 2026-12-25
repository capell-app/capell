<?php

declare(strict_types=1);

use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Rollback\VersionComparisonData;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Term;
use Capell\Core\Models\Translation;
use Capell\Core\Tests\Support\StagedPageCopies;

const STAGED_IN = 42;
const STAGED_ELSEWHERE = 43;

beforeEach(function (): void {
    $this->copies = new StagedPageCopies;
});

afterEach(function (): void {
    $this->copies->end();
});

/** A page on the site at /company/about, with its first version recorded. */
function publishedPage(): Page
{
    $company = Page::factory()->createOne(['name' => 'Company']);
    $language = $company->site->language;
    Translation::factory()->translatable($company)->language($language)->slug('company')->createOne();

    $page = Page::factory()->parent($company)->createOne(['name' => 'About us', 'visible_from' => now()->subMonth()->startOfDay()]);
    Translation::factory()->translatable($page)->language($language)->slug('about')->createOne(['title' => 'About', 'content' => '<p>Live words</p>']);
    $page->refresh()->load(['translations', 'pageUrls'])->save();

    return $page->refresh();
}

/**
 * @param  array<string, mixed>  $state
 * @return array{words: array<int, array{0: string, 1: string}>, addresses: list<string>} the same for two states whose rows are not in the same order
 */
function wordsAndAddresses(array $state): array
{
    $words = array_map(fn (array $translation): array => [$translation['title'], $translation['meta']['slug']], array_column($state['translations'], null, 'language_id'));
    $addresses = array_map(fn (array $url): string => ($url['type'] ?? 'main') . ' ' . $url['url'], $state['pageUrls']);
    ksort($words);
    sort($addresses);

    return ['words' => $words, 'addresses' => $addresses];
}

/**
 * Saves the copy the way an editor does: its version is recorded when the action ends, after its workspace was left.
 *
 * @param  array<string, mixed>  $attributes
 */
function saveCopy(StagedPageCopies $copies, Page $copy, string $title, string $slug, array $attributes = []): int
{
    resolve(PageRevisionBatch::class)->run(fn (): bool => $copies->runInRecordContext($copy, function () use ($copy, $title, $slug, $attributes): bool {
        $words = $copy->translations()->oldest('id')->firstOrFail();
        $words->forceFill(['title' => $title, 'content' => '<p>' . $title . '</p>', 'meta' => [...(array) $words->meta, 'slug' => $slug]])->save();

        return $copy->refresh()->load(['translations', 'pageUrls'])->forceFill($attributes)->save();
    }));

    return resolve(RollbackService::class)->currentVersion($copy->uuid);
}

/** Makes the version one that an earlier release recorded, which did not say whose it is. */
function forgetWhoseItIs(Page $page, int $version): void
{
    $recorded = StoredEvent::query()->where('aggregate_uuid', $page->uuid)->where('aggregate_version', $version)->sole();
    $recorded->meta_data->forget(CapellAggregateRoot::META_WORKSPACE_ID);
    $recorded->save();
}

function setPropertyValue(Page $page, PropertyDefinition $definition, string $value, ?Translation $translation = null): void
{
    PagePropertyValue::query()->updateOrCreate(
        ['site_id' => $page->site_id, 'page_id' => $page->getKey(), 'property_definition_id' => $definition->getKey(), 'translation_id' => $translation?->getKey()],
        ['value_text' => $value],
    );
}

it('records the words and addresses of a staged copy, though its workspace is left by then', function (): void {
    $page = publishedPage();
    $copy = $this->copies->stage($page, STAGED_IN);

    $version = saveCopy($this->copies, $copy, 'New words', 'about-new');
    $state = resolve(RollbackService::class)->targetStateAt($page->uuid, $version);

    expect(array_column($state['translations'], 'title'))->toBe(['New words'])
        ->and(array_column($state['pageUrls'], 'url'))->toContain('/company/about-new')
        ->and($state)->toEqual($this->copies->stateOf($copy));
});

it('brings the words of a staged copy to the live page, which stays at its own address', function (): void {
    $page = publishedPage();
    $language = $page->site->language;
    $copy = $this->copies->stage($page, STAGED_IN);
    $elsewhere = $this->copies->stage($page, STAGED_ELSEWHERE);
    saveCopy($this->copies, $elsewhere, 'Words elsewhere', 'about-elsewhere');
    $headline = PropertyDefinition::factory()->createOne();
    setPropertyValue($copy, $headline, 'New headline');
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new', ['name' => 'About the team', 'parent_id' => null, 'order' => 9, 'visible_from' => now()->addYear(), 'visible_until' => now()->addYears(2)]);
    // Added on the live page after it was staged.
    Translation::factory()->translatable($page)->language(Language::factory()->createOne())->slug('amdanom-ni')->createOne(['title' => 'Amdanom ni']);
    $page->terms()->attach(Term::factory()->createOne(), ['position' => 0]);
    setPropertyValue($page, $headline, 'Headline');
    $page->refresh()->load(['translations', 'pageUrls'])->save();

    $live = $this->copies->stateOf($page);
    $before = resolve(RollbackService::class)->currentVersion($page->uuid);
    $copies = [$this->copies->stateOf($copy), $this->copies->stateOf($elsewhere)];
    $preview = BuildRollbackPreviewAction::run($page, $version);

    expect(array_column($preview->issues, 'code'))->toBe(['version_of_another_copy'])
        ->and($preview->issues[0]->message)->toBe('This version was saved for a copy of the page in a workspace, so its words may never have been published. The web address, parent page and publication dates stay as they are now.')
        ->and(array_column($preview->fields, 'path'))->toEqualCanonicalizing(['attributes', 'translations', 'propertyValues'])
        // Nobody has reviewed these words, so a caller that does not ask first cannot put them on the page.
        ->and(fn (): mixed => ApplyRollbackAction::run($page, $version))->toThrow(RollbackBlocked::class)
        ->and($this->copies->stateOf($page))->toEqual($live)
        ->and(resolve(RollbackService::class)->currentVersion($page->uuid))->toBe($before);

    ApplyRollbackAction::run($page, $version, acceptPartial: true);

    $restored = $this->copies->stateOf($page);
    [$english, $welsh] = $live['translations'];

    expect($restored)->toEqual([
        ...$live,
        'attributes' => [...$live['attributes'], 'name' => 'About the team'],
        'translations' => [[...$english, 'title' => 'New words', 'content' => '<p>New words</p>'], $welsh],
        'propertyValues' => [[...$live['propertyValues'][0], 'value_text' => 'New headline']],
    ])
        ->and(ResolvePublicPageByUrlAction::run($page->site, $language, '/company/about')->fields?->title)->toBe('New words')
        ->and(ResolvePublicPageByUrlAction::run($page->site, $language, '/about-new')->found())->toBeFalse()
        ->and([$this->copies->stateOf($copy), $this->copies->stateOf($elsewhere)])->toEqual($copies)
        ->and(resolve(RollbackService::class)->targetStateAt($page->uuid, $before + 1))->toEqual($restored);

    ApplyRollbackAction::run($page, $before);
    expect($this->copies->stateOf($page))->toEqual($live);
});

it('restores a version of a staged copy inside its workspace, and leaves the live page alone', function (): void {
    $page = publishedPage();
    $live = $this->copies->stateOf($page);
    $copy = $this->copies->stage($page, STAGED_IN);
    $welsh = Language::factory()->createOne();
    $this->copies->runInRecordContext($copy, fn (): Translation => Translation::factory()->translatable($copy)->language($welsh)->slug('amdanom-ni')->createOne());
    // Until it is published, a copy keeps its values for one language with the translation of the live page.
    $teaser = PropertyDefinition::factory()->createOne(['localised' => true]);
    setPropertyValue($copy, $teaser, 'New teaser', $page->translations()->sole());
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new');
    $staged = $this->copies->stateOf($copy);

    // Its rows are gone for good, so the restore makes new ones, with model events off.
    $this->copies->runInRecordContext($copy, function () use ($copy, $welsh): void {
        $copy->translations()->where('language_id', $welsh->getKey())->forceDelete();
        $copy->pageUrls()->where('language_id', $welsh->getKey())->forceDelete();
    });
    setPropertyValue($copy, $teaser, 'Newer teaser', $page->translations()->sole());
    saveCopy($this->copies, $copy, 'Newer words', 'about-newer');

    ApplyRollbackAction::run($copy->refresh(), $version);

    $workspacesOf = fn (string $model, string $owner): array => $model::query()->withoutGlobalScopes()->where($owner . '_type', $copy->getMorphClass())
        ->where($owner . '_id', $copy->getKey())->pluck('workspace_id')->unique()->map(fn (mixed $id): int => (int) $id)->values()->all();

    expect(wordsAndAddresses($this->copies->stateOf($copy)))->toBe(wordsAndAddresses($staged))
        ->and($copy->propertyValues()->pluck('value_text')->all())->toBe(['New teaser'])
        ->and($workspacesOf(Translation::class, 'translatable'))->toBe([STAGED_IN])
        ->and($workspacesOf(PageUrl::class, 'pageable'))->toBe([STAGED_IN])
        ->and($this->copies->stateOf($page))->toEqual($live);
});

it('brings the words of the live page back into a staged copy, which keeps its own address', function (): void {
    $page = publishedPage();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);
    $live = $this->copies->stateOf($page);
    $copy = $this->copies->stage($page, STAGED_IN);
    saveCopy($this->copies, $copy, 'New words', 'about-new');
    $staged = $this->copies->stateOf($copy);

    $preview = ApplyRollbackAction::run($copy, $first, acceptPartial: true);

    $restored = $this->copies->stateOf($copy);

    expect(array_column($preview->issues, 'message'))->toBe(['This version may be of the page itself or of another copy, so the web address, parent page and publication dates of this copy stay as they are now.'])
        ->and(array_column($restored['translations'], 'title'))->toBe(['About'])
        ->and(data_get($restored, 'translations.0.meta.slug'))->toBe('about-new')
        ->and($restored['pageUrls'])->toEqual($staged['pageUrls'])
        ->and($this->copies->stateOf($page))->toEqual($live);
});

it('keeps the words of a staged copy that nobody recorded yet when another version is restored in it', function (bool $savedBefore): void {
    $page = publishedPage();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);
    $copy = $this->copies->stage($page, STAGED_IN);
    $last = $savedBefore ? saveCopy($this->copies, $copy, 'Older words', 'about-new') : $first;
    // As a package stages them: without a version.
    $this->copies->runInRecordContext($copy, fn (): bool => $copy->translations()->sole()->forceFill(['title' => 'New words'])->saveQuietly());

    ApplyRollbackAction::run($copy, $first, acceptPartial: true);
    expect(array_column($this->copies->stateOf($copy)['translations'], 'title'))->toBe(['About'])
        ->and(resolve(RollbackService::class)->currentVersion($page->uuid))->toBe($last + 2);

    ApplyRollbackAction::run($copy, $last + 1);
    expect(array_column($this->copies->stateOf($copy)['translations'], 'title'))->toBe(['New words'])
        // Its last version holds it by now.
        ->and(resolve(RollbackService::class)->currentVersion($page->uuid))->toBe($last + 3);
})->with(['never saved' => [false], 'saved before' => [true]]);

it('asks the last version of the page itself, or of the copy, whether it holds what is there now', function (): void {
    $page = publishedPage();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);
    $copy = $this->copies->stage($page, STAGED_IN);
    $recorded = fn (): array => [resolve(RollbackService::class)->isRecorded($page), resolve(RollbackService::class)->isRecorded($copy)];

    expect($recorded())->toBe([true, false]);

    saveCopy($this->copies, $copy, 'New words', 'about-new');
    // A review step is a version without words.
    PageAggregate::retrieve($page->uuid)->submitForReview()->persist();
    forgetWhoseItIs($page, $first);
    expect($recorded())->toBe([true, true]);

    $page->translations()->sole()->forceFill(['title' => 'Changed on the page'])->saveQuietly();
    expect($recorded())->toBe([false, true]);
});

it('leaves the property values of the live page alone when some are for one language, and says so first', function (): void {
    $page = publishedPage();
    $words = $page->translations()->sole();
    [$headline, $teaser] = [PropertyDefinition::factory()->createOne(), PropertyDefinition::factory()->createOne(['localised' => true])];
    $copy = $this->copies->stage($page, STAGED_IN);
    setPropertyValue($copy, $headline, 'New headline');
    setPropertyValue($copy, $teaser, 'New teaser', $words);
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new');
    setPropertyValue($page, $headline, 'Headline');
    setPropertyValue($page, $teaser, 'Teaser', $words);

    $preview = BuildRollbackPreviewAction::run($page, $version);
    ApplyRollbackAction::run($page, $version, acceptPartial: true);

    expect(array_column($preview->issues, 'code'))->toBe(['version_of_another_copy', 'version_property_values_stay'])
        ->and(array_column($preview->fields, 'path'))->not->toContain('propertyValues')
        ->and($page->translations()->sole()->title)->toBe('New words')
        ->and($page->propertyValues()->pluck('value_text')->all())->toEqualCanonicalizing(['Headline', 'Teaser']);
});

it('says that a version may be of a staged copy when it does not say whose it is, and refuses it where nobody is asked', function (): void {
    $page = publishedPage();
    $copy = $this->copies->stage($page, STAGED_IN);
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new', ['visible_from' => now()->addYear()]);
    forgetWhoseItIs($page, $version);

    [$live, $staged] = [$this->copies->stateOf($page), $this->copies->stateOf($copy)];
    $preview = BuildRollbackPreviewAction::run($page, $version);

    expect(array_column($preview->issues, 'code'))->toBe(['version_of_unknown_copy'])
        ->and($preview->issues[0]->message)->toBe('It is not known whether this version was saved for the page itself or for a copy in a workspace, so its words may never have been published. If it was saved without terms or property values, the page keeps its own. Check the changes before you restore it.')
        ->and(fn (): mixed => ApplyRollbackAction::run($page, $version))->toThrow(RollbackBlocked::class)
        ->and($this->copies->stateOf($page))->toEqual($live);

    // Most of these are of the page itself, so someone who was told gets all of it.
    ApplyRollbackAction::run($page, $version, acceptPartial: true);

    expect(wordsAndAddresses($this->copies->stateOf($page)))->toBe(wordsAndAddresses($staged))
        ->and($this->copies->stateOf($copy))->toEqual($staged);
});

it('takes nothing off the page that a version has nothing of when it does not say whose it is', function (): void {
    $page = publishedPage();
    $page->terms()->attach(Term::factory()->createOne(), ['position' => 0]);
    setPropertyValue($page, PropertyDefinition::factory()->createOne(), 'Headline');
    $copy = $this->copies->stage($page, STAGED_IN);
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new');
    forgetWhoseItIs($page, $version);
    $live = $this->copies->stateOf($page);

    $preview = BuildRollbackPreviewAction::run($page, $version);
    ApplyRollbackAction::run($page, $version, acceptPartial: true);

    $restored = $this->copies->stateOf($page);

    expect(resolve(RollbackService::class)->targetStateAt($page->uuid, $version))->toMatchArray(['propertyValues' => [], 'terms' => []])
        ->and($restored['terms'])->toEqual($live['terms'])->toHaveCount(1)
        ->and($restored['propertyValues'])->toEqual($live['propertyValues'])->toHaveCount(1)
        ->and(array_column($restored['translations'], 'title'))->toBe(['New words'])
        ->and(array_column($preview->fields, 'path'))->toEqualCanonicalizing(['translations', 'pageUrls']);
});

it('compares a version with the one before it of the same copy, and the first of a copy with the page', function (): void {
    $page = publishedPage();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);
    $copy = $this->copies->stage($page, STAGED_IN);
    $staged = saveCopy($this->copies, $copy, 'New words', 'about-new');
    $page->translations()->sole()->forceFill(['title' => 'Who we are'])->save();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $second = resolve(RollbackService::class)->currentVersion($page->uuid);
    $stagedLater = saveCopy($this->copies, $copy, 'Newer words', 'about-new');
    $compare = fn (int $version): VersionComparisonData => CompareWithPreviousVersionAction::run($page, $version);

    expect($compare($staged)->previousVersion)->toBe($first)
        ->and($compare($second)->previousVersion)->toBe($first)
        ->and(json_encode($compare($second)->fields))->toContain('Who we are')->not->toContain('New words')
        ->and($compare($stagedLater)->previousVersion)->toBe($staged);

    // One that does not say whose it is counts as the page's.
    forgetWhoseItIs($page, $first);
    expect($compare($second)->previousVersion)->toBe($first)
        ->and($compare($staged)->previousVersion)->toBe($first);
});

it('refuses to restore a staged copy where its workspace cannot be entered', function (): void {
    $page = publishedPage();
    $copy = $this->copies->stage($page, STAGED_IN);
    $version = saveCopy($this->copies, $copy, 'New words', 'about-new');
    saveCopy($this->copies, $copy, 'Newer words', 'about-newer');
    $staged = $this->copies->stateOf($copy);

    $this->copies->canBeEntered = false;
    $preview = BuildRollbackPreviewAction::run($copy, $version);

    expect(array_column($preview->blockingIssues(), 'message'))->toBe(['A version of this copy can only be restored by someone who can use its workspace.'])
        ->and(fn (): mixed => ApplyRollbackAction::run($copy, $version, acceptPartial: true))->toThrow(RollbackBlocked::class);

    $this->copies->canBeEntered = true;
    expect($this->copies->stateOf($copy))->toEqual($staged);
});
