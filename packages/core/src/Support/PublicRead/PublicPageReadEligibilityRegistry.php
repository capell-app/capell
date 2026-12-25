<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Capell\Core\Contracts\PublicRead\EvaluatesPageReadsForVisitor;
use Capell\Core\Contracts\PublicRead\FingerprintsPublicReadRules;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Throwable;

/**
 * Collects public-read eligibility decisions from packages.
 *
 * A page is publicly readable only when every contributor allows it. A
 * contributor that throws, or answers for the wrong number of candidates,
 * denies the whole batch, so a projection omits pages rather than publishing
 * an address whose access rules could not be evaluated.
 *
 * Contributors always receive absolute URLs. A relative address is resolved
 * against the domain it is published on (the candidate's publishedOn) before
 * any contributor sees it; one without that domain is denied. While packages
 * restrict reads, a revision that cannot be read denies everything.
 *
 * A list asks allowsMany(), which also leaves out the records that are open
 * but stay out of lists (PublicListingRegistry). Whoever opens one page, at
 * its own address, asks allows() or mayBeRead(), which do not.
 *
 * A list on a page that is itself closed to strangers asks allowsManyFor():
 * what the visitor who is asking may open.
 *
 * @experimental
 *
 * @extends AbstractKeyedRegistry<PublicPageReadEligibility>
 */
final class PublicPageReadEligibilityRegistry extends AbstractKeyedRegistry
{
    public function register(PublicPageReadEligibility $eligibility): self
    {
        $this->setItem($eligibility->key(), $eligibility);

        return $this;
    }

    public function hasContributors(): bool
    {
        return $this->allItems() !== [];
    }

    /**
     * Whether a list can come out shorter than what is published: a rule restricts reads, or a record may stay out of
     * lists. With a type, whether a list of only that type can.
     */
    public function filtersLists(?string $pageableType = null): bool
    {
        if ($this->hasContributors()) {
            return true;
        }

        $listing = resolve(PublicListingRegistry::class);

        return $pageableType === null ? $listing->hasContributors() : $listing->answersFor($pageableType);
    }

    /** Whether one page may be opened at its address. */
    public function allows(PublicPageReadCandidateData $candidate): bool
    {
        return $this->mayBeRead([$candidate])[0];
    }

    /**
     * Which entries a public list may hold: those a visitor may open and that
     * do not stay out of lists.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return list<bool> one decision per candidate, in order
     */
    public function allowsMany(array $candidates): array
    {
        $candidates = array_values($candidates);
        $listed = resolve(PublicListingRegistry::class)->mayBeListed($candidates);

        return array_map(
            static fn (bool $mayBeRead, bool $mayBeListed): bool => $mayBeRead && $mayBeListed,
            $this->mayBeRead($candidates),
            $listed,
        );
    }

    /** Whether a package can answer for one visitor, so that the answer may not be kept for another. */
    public function answersForVisitors(): bool
    {
        return $this->visitorContributors() !== [];
    }

    /**
     * Which entries a list on a page that is itself closed to strangers may
     * hold: those this visitor may open and that do not stay out of lists.
     * Asks the contributors that can answer for a visitor. While there is one
     * (answersForVisitors()), the answer may not be stored, and a contributor
     * that cannot answer for a visitor is asked as for everybody.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return list<bool> one decision per candidate, in order
     */
    public function allowsManyFor(Request $visitor, array $candidates): array
    {
        $candidates = array_values($candidates);
        $listed = resolve(PublicListingRegistry::class)->mayBeListed($candidates);

        return array_map(
            static fn (bool $mayBeRead, bool $mayBeListed): bool => $mayBeRead && $mayBeListed,
            $this->decide(
                $candidates,
                $this->answersForVisitors() ? array_values($this->allItems()) : [],
                static fn (PublicPageReadEligibility $contributor, array $evaluated): array => $contributor instanceof EvaluatesPageReadsForVisitor
                    ? $contributor->areReadableBy($visitor, $evaluated)
                    : $contributor->arePubliclyReadable($evaluated),
            ),
            $listed,
        );
    }

    /**
     * Whether each page may be opened at its address, in a list or not.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return list<bool> one decision per candidate, in order
     */
    public function mayBeRead(array $candidates): array
    {
        return $this->decide(
            array_values($candidates),
            array_values($this->allItems()),
            static fn (PublicPageReadEligibility $eligibility, array $evaluated): array => $eligibility->arePubliclyReadable($evaluated),
        );
    }

    /**
     * A digest of every contributor's stored rule inputs, in key order. A
     * contributor that does not fingerprint its inputs contributes only its
     * key, so its changes are detected only when it records them through
     * RecordPublicReadEligibilityChangeAction. Throws when a contributor
     * cannot read its inputs.
     */
    public function fingerprint(): string
    {
        $parts = [];

        foreach ($this->allItems() as $eligibility) {
            $parts[$eligibility->key()] = $eligibility instanceof FingerprintsPublicReadRules ? $eligibility->publicReadRulesFingerprint() : '';
        }

        ksort($parts);

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /**
     * The earliest scheduled moment after $now at which any contributor's
     * decisions may change. A contributor that fails answers $now, so nothing
     * built from its rules is stored.
     */
    public function nextTransitionAfter(CarbonImmutable $now, ?int $siteId = null): ?CarbonImmutable
    {
        $next = null;

        foreach ($this->allItems() as $eligibility) {
            if (! $eligibility instanceof SchedulesPublicReadTransitions) {
                continue;
            }

            try {
                $transition = $eligibility->nextPublicReadTransitionAfter($now, $siteId);
            } catch (Throwable $throwable) {
                report($throwable);

                return $now;
            }

            if ($transition instanceof CarbonImmutable && (! $next instanceof CarbonImmutable || $transition->lessThan($next))) {
                $next = $transition;
            }
        }

        return $next;
    }

    /** @return list<EvaluatesPageReadsForVisitor> */
    private function visitorContributors(): array
    {
        return array_values(array_filter(
            $this->allItems(),
            static fn (PublicPageReadEligibility $eligibility): bool => $eligibility instanceof EvaluatesPageReadsForVisitor,
        ));
    }

    /**
     * @template TContributor of object
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @param  list<TContributor>  $contributors
     * @param  Closure(TContributor, list<PublicPageReadCandidateData>): list<bool>  $ask
     * @return list<bool> one decision per candidate, in order
     */
    private function decide(array $candidates, array $contributors, Closure $ask): array
    {
        if ($candidates === []) {
            return [];
        }

        if ($contributors === []) {
            return array_fill(0, count($candidates), true);
        }

        // Whatever is built from these decisions may be cached only while they hold.
        $consulted = resolve(PublicReadResponseStamps::class);

        foreach ($candidates as $candidate) {
            $consulted->record($candidate->siteId);
        }

        // Rules whose revision cannot be read cannot be trusted to be current.
        if (resolve(PublicReadEligibilityRevision::class)->current() === null) {
            return array_fill(0, count($candidates), false);
        }

        $absolute = $this->absoluteCandidates($candidates);
        $decisions = array_map(static fn (?PublicPageReadCandidateData $candidate): bool => $candidate instanceof PublicPageReadCandidateData, $absolute);
        $indexes = array_keys(array_filter($absolute, static fn (?PublicPageReadCandidateData $candidate): bool => $candidate instanceof PublicPageReadCandidateData));

        if ($indexes === []) {
            return $decisions;
        }

        /** @var list<PublicPageReadCandidateData> $evaluated */
        $evaluated = array_values(array_filter($absolute, static fn (?PublicPageReadCandidateData $candidate): bool => $candidate instanceof PublicPageReadCandidateData));

        foreach ($contributors as $contributor) {
            try {
                $answers = $ask($contributor, $evaluated);
            } catch (Throwable $throwable) {
                report($throwable);

                return array_fill(0, count($candidates), false);
            }

            if (count($answers) !== count($evaluated)) {
                return array_fill(0, count($candidates), false);
            }

            foreach (array_values($answers) as $position => $answer) {
                if ($answer !== true) {
                    $decisions[$indexes[$position]] = false;
                }
            }
        }

        return array_values($decisions);
    }

    /**
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return list<PublicPageReadCandidateData|null>
     */
    private function absoluteCandidates(array $candidates): array
    {
        return array_map(function (PublicPageReadCandidateData $candidate): ?PublicPageReadCandidateData {
            $url = trim($candidate->url);

            if ($url === '') {
                return null;
            }

            if ($this->isAbsolute($url)) {
                return $candidate;
            }

            // A relative address belongs to the domain it is published on; without one it is denied.
            if ($candidate->publishedOn === null || ! $this->isAbsolute($candidate->publishedOn) || str_starts_with($url, '//')) {
                return null;
            }

            return new PublicPageReadCandidateData(
                url: rtrim($candidate->publishedOn, '/') . '/' . ltrim($url, '/'),
                siteId: $candidate->siteId,
                languageId: $candidate->languageId,
                pageableType: $candidate->pageableType,
                pageableId: $candidate->pageableId,
                publishedOn: $candidate->publishedOn,
            );
        }, $candidates);
    }

    private function isAbsolute(string $url): bool
    {
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);
        $host = parse_url(trim($url), PHP_URL_HOST);

        return in_array(is_string($scheme) ? strtolower($scheme) : null, ['http', 'https'], true) && is_string($host) && $host !== '';
    }
}
