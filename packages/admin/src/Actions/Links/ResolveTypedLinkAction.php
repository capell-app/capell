<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Links;

use Capell\Admin\Data\Links\PageLinkData;
use Capell\Admin\Data\Links\ResolvedLinkData;
use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns what a writer typed as a link into an address that works on the public page, or
 * says in plain words why it would not. An address is only accepted if the public page's
 * own filter keeps it, so the two cannot disagree.
 *
 * @method static ResolvedLinkData run(string $typed, ?int $siteId = null, ?int $languageId = null)
 */
final class ResolveTypedLinkAction
{
    use AsFake;
    use AsObject;

    /** Spaces of every kind, and the invisible marks that come with text copied from a page or a contact card. */
    private const string BLANK = '[\s\p{Z}\p{Cf}]';

    /** 2026-12-22, 22.12.2026, 20261222 and 2026-2027 are written with the same marks as a phone number. */
    private const string DATE = '/^(?:(?:19|20)\d{2}\D+\d{1,2}\D+\d{1,2}|\d{1,2}\D+\d{1,2}\D+(?:19|20)?\d{2}|(?:19|20)\d{2}\D+(?:19|20)\d{2}|(?:19|20)\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01]))$/u';

    public function handle(string $typed, ?int $siteId = null, ?int $languageId = null): ResolvedLinkData
    {
        $typed = (string) preg_replace('/^' . self::BLANK . '+|' . self::BLANK . '+$/u', '', $typed);

        if (preg_match('/^www\.[^\s.\/?#]+\.[^\s.\/?#]/iu', $typed) === 1) {
            return $this->checked('https://' . $typed);
        }

        if (preg_match('/^(?:https?:|[\/#])/i', $typed) === 1) {
            return $this->checked($typed);
        }

        if (preg_match('/^tel:(.*)$/isu', $typed, $phone) === 1) {
            return $this->phone($phone[1]);
        }

        if (preg_match('/^(?:\+|\(?0)[\d\s\p{Z}\p{Cf}().-]{6,}$/u', $typed) === 1 && ! $this->isDate($typed)) {
            return $this->phone($typed);
        }

        if (preg_match('/^mailto:|^[^\s:\/]+@/iu', $typed) === 1) {
            return $this->checked('mailto:' . preg_replace('/^mailto:/i', '', $typed), (string) __('capell-admin::link_box.problems.email'));
        }

        // Anything that names another scheme, such as javascript:, is never looked up or suggested.
        if (preg_match('/[:\\\\\x00-\x1F\x7F]/', $typed) === 1) {
            return $this->refused();
        }

        return $this->page($typed, $siteId, $languageId);
    }

    /** Asked only once no live page has this name, as a page can be named after a number. */
    private function isPhoneNumber(string $typed): bool
    {
        $isComputerAddress = preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/', $typed) === 1;

        return preg_match('/^(?:[\s\p{Z}\p{Cf}().-]*\d){7,15}[\s\p{Z}\p{Cf}().-]*$/u', $typed) === 1
            && ! $isComputerAddress
            && ! $this->isDate($typed);
    }

    private function isDate(string $typed): bool
    {
        return preg_match(self::DATE, $typed) === 1;
    }

    private function phone(string $number): ResolvedLinkData
    {
        // "+44 (0)20 …" shows the 0 to leave out when dialling from abroad.
        $number = str_starts_with(ltrim($number), '+') ? str_replace('(0)', '', $number) : $number;
        $address = 'tel:' . preg_replace('/[\s\p{Z}\p{Cf}().-]+/u', '', $number);

        return $this->checked($address, (string) __('capell-admin::link_box.problems.phone'));
    }

    private function checked(string $address, ?string $problem = null): ResolvedLinkData
    {
        $isWebAddress = preg_match('/^https?:/i', $address) === 1;
        $host = $isWebAddress ? parse_url($address, PHP_URL_HOST) : null;

        if ($isWebAddress && (! is_string($host) || preg_match('/\s/u', $host) === 1)) {
            return $this->refused($problem);
        }

        return $this->survivesPublicPage($address)
            ? ResolvedLinkData::to($address)
            : $this->refused($problem);
    }

    private function page(string $typed, ?int $siteId, ?int $languageId): ResolvedLinkData
    {
        $pages = $siteId === null || $typed === '' ? [] : $this->livePagesNamed($typed, $siteId, $languageId);

        return match (true) {
            count($pages) === 1 => $this->checked($pages[0]->address),
            $pages !== [] => ResolvedLinkData::refused((string) __('capell-admin::link_box.problems.several_pages', ['typed' => $typed])),
            $this->isPhoneNumber($typed) => $this->phone($typed),
            ! $this->isDate($typed) && preg_match('/^[^\s.\/]+(?:\.[^\s.\/]+)+(?:\/\S*)?$/u', $typed) === 1 => ResolvedLinkData::refused((string) __('capell-admin::link_box.problems.needs_https', ['typed' => $typed])),
            $siteId === null => $this->refused(),
            default => ResolvedLinkData::refused((string) __('capell-admin::link_box.problems.no_page', ['typed' => $typed])),
        };
    }

    /**
     * Live pages whose title is the typed word, or whose address ends with it.
     *
     * @return list<PageLinkData>
     */
    private function livePagesNamed(string $typed, int $siteId, ?int $languageId): array
    {
        $path = '/' . mb_strtolower(trim($typed, '/'));
        $name = mb_strtolower($typed);

        $access = SiteAccess::current();
        $type = (new Page)->getMorphClass();
        $titled = $access->query(Translation::class)->where('translatable_type', $type)->whereLike('title', $typed)->select('translatable_id');
        $addressed = $access->query(PageUrl::class)->where('pageable_type', $type)->whereLike('url', '%' . $path)->select('pageable_id');

        $pages = BuildLinkablePagesQueryAction::run($siteId, $languageId)
            ->published()
            ->where(static fn (Builder $match): Builder => $match
                ->whereLike($match->qualifyColumn('name'), $typed)
                ->orWhereIn($match->getModel()->getQualifiedKeyName(), $titled)
                ->orWhereIn($match->getModel()->getQualifiedKeyName(), $addressed))
            ->limit(50)
            ->get()
            // The database reads % and _ in the typed word as "anything", so compare again here.
            ->filter(static fn (Page $page): bool => mb_strtolower($page->name) === $name
                || mb_strtolower((string) $page->translations->first()?->title) === $name
                || str_ends_with(mb_strtolower((string) $page->pageUrls->first()?->url), $path));

        return array_values($pages->map(static fn (Page $page): PageLinkData => PageLinkData::fromLinkablePage($page))->all());
    }

    private function survivesPublicPage(string $address): bool
    {
        $link = resolve(SanitizesPublicHtml::class)->sanitize(
            '<a href="' . e($address) . '">link</a>',
            HtmlSanitizerProfile::RichText,
        );

        return str_contains($link, ' href="');
    }

    private function refused(?string $problem = null): ResolvedLinkData
    {
        return ResolvedLinkData::refused($problem ?? (string) __('capell-admin::link_box.problems.unusable'));
    }
}
