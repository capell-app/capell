<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\Content\ExtractTextContentAction;
use Capell\Core\Actions\PublicRead\PageUrlsArePubliclyReadableAction;
use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Data\LlmsTxtEntryData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\PublicRead\RobotsDirectives;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The free baseline llms.txt (https://llmstxt.org): the site's public, indexable pages as a
 * Markdown link list, or with each page's text for llms-full.txt. Packages such as the SEO
 * Suite replace it with a curated version by registering the same paths first.
 *
 * @method static string run(Site $site, Language $language, string $baseUrl, bool $full = false)
 */
final class GenerateLlmsTxtAction
{
    use AsFake;
    use AsObject;

    /** Bounds the response for very large sites; the pages read first are the oldest. */
    private const MAX_PAGES = 500;

    public function handle(Site $site, Language $language, string $baseUrl, bool $full = false): string
    {
        $site->loadMissing('translations');
        $siteTranslation = $site->translations->firstWhere('language_id', $language->id) ?? $site->translations->first();
        $siteTitle = $this->line($siteTranslation instanceof Translation ? $siteTranslation->title : null) ?: $this->line($site->name);
        $siteDescription = $siteTranslation instanceof Translation ? $this->line($siteTranslation->getMeta('description')) : '';

        $lines = ['# ' . ($siteTitle === '' ? 'Site' : $siteTitle), ''];
        if ($siteDescription !== '') {
            $lines[] = '> ' . $siteDescription;
            $lines[] = '';
        }

        $entries = $this->entries($site, $language);

        if ($full) {
            foreach ($entries as $entry) {
                $lines[] = '## ' . $entry['title'];
                $lines[] = '';
                $lines[] = 'URL: ' . $entry['url'];
                $lines[] = '';
                if ($entry['text'] !== '') {
                    $lines[] = $entry['text'];
                    $lines[] = '';
                }
            }

            return implode("\n", $lines);
        }

        $lines[] = '## Pages';
        $lines[] = '';
        foreach ($entries as $entry) {
            $lines[] = new LlmsTxtEntryData($this->linkText($entry['title']), $entry['url'], $entry['description'])->toMarkdownLine();
        }

        $lines[] = '';
        $lines[] = '## Optional';
        $lines[] = '';
        $lines[] = '- [Full text](' . rtrim($baseUrl, '/') . '/llms-full.txt): every page above with its text';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @return list<array{title: string, url: string, description: string, text: string}>
     */
    private function entries(Site $site, Language $language): array
    {
        $urls = PageUrl::query()
            ->where('pageable_type', (new Page)->getMorphClass())
            ->where('site_id', $site->id)
            ->where('language_id', $language->id)
            ->where('status', true)
            ->whereNull('type')
            ->whereHas('siteDomain', static fn (Builder $domain): Builder => $domain->where('status', true))
            ->whereHasMorph('pageable', [Page::class], $this->publishedPages(...))
            ->with(['siteDomain', 'pageable.translations', 'pageable.layout'])
            ->orderBy('id')
            ->limit(self::MAX_PAGES)
            ->get()
            ->all();
        $urls = array_values($urls);

        $readable = PageUrlsArePubliclyReadableAction::run($urls);
        $pages = array_filter(array_map(static fn (PageUrl $url): mixed => $url->pageable, $urls), static fn (mixed $page): bool => $page instanceof Page);
        $hidden = array_combine(array_keys($pages), resolve(PublicPageTextRegistry::class)->areHidden(array_values($pages)));
        $entries = [];

        foreach ($urls as $position => $url) {
            $page = $url->pageable;
            if (! ($readable[$position] ?? false)) {
                continue;
            }

            if (! $page instanceof Page) {
                continue;
            }

            if ($url->full_url === null) {
                continue;
            }

            $page->setRelation('translation', $page->translations->firstWhere('language_id', $language->id));
            if (RobotsDirectives::keepOut(ResolvePageRobotsDirectivesAction::run($page, $language))) {
                continue;
            }

            $translation = $page->getRelation('translation');
            if (! $translation instanceof Translation) {
                continue;
            }

            $title = $this->line($translation->title);
            if ($title === '') {
                continue;
            }

            $text = ResolvePublicPageTextAction::run($page, $translation, $hidden[$position] ?? true);

            $entries[] = [
                'title' => $title,
                'url' => $url->full_url,
                'description' => $this->line($text->description),
                'text' => trim((string) ExtractTextContentAction::run($text->content)),
            ];
        }

        return $entries;
    }

    /**
     * @param  EloquentBuilder<Page>  $pages
     * @return EloquentBuilder<Page>
     */
    private function publishedPages(EloquentBuilder $pages): EloquentBuilder
    {
        return $pages->published()
            ->whereHas('blueprint', static fn (Builder $blueprint): Builder => $blueprint->enabled()->accessible());
    }

    private function line(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($value))) : '';
    }

    private function linkText(string $text): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], $text);
    }
}
