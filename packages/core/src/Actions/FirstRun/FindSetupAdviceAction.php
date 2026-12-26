<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds advice to the owner that guided setup wrote on a page and nobody has replaced yet, such as "Give the
 * best way to reach you first". The setup kept the words it wrote, so they are compared with what the page
 * says now, and a paragraph the owner changed or deleted is never found. The home page holds finished text,
 * and so does a developer's sample page.
 */
final class FindSetupAdviceAction
{
    use AsFake;
    use AsObject;

    /** Anything shorter is a heading or a stray word, which an owner may well write too. */
    private const int SHORTEST_ADVICE = 30;

    /**
     * @param  mixed  $words  what the page's editor holds now, in any shape; the stored words are read without it
     * @return string|null the first advice still on the page, as plain text
     */
    public function handle(Page $page, mixed $words = null): ?string
    {
        $site = $page->loadMissing('site')->site;

        if (! $site instanceof Site
            || ! in_array((string) $page->uuid, ResolveGuidedSetupStateAction::setupPageUuids($site), true)
            || data_get($site->meta, 'guided_setup.track') === GuidedSetupTrack::Developer->value) {
            return null;
        }

        $advice = $this->advice($site);

        if ($advice === []) {
            return null;
        }

        $words ??= $page->translations()->get()->map(static fn (Translation $translation): mixed => $translation->content)->all();
        $written = $this->plain($this->strings($words));

        return array_find($advice, static fn (string $paragraph): bool => str_contains($written, $paragraph));
    }

    /** @return list<string> every paragraph setup wrote on the pages beside the home page */
    private function advice(Site $site): array
    {
        $advice = [];

        foreach ((array) data_get($site->meta, 'guided_setup.spec.pages', []) as $page) {
            if (! is_array($page)) {
                continue;
            }

            if (($page['slug'] ?? null) === BuildGuidedSetupSpecAction::HOME_SLUG) {
                continue;
            }

            foreach ((array) ($page['sections'] ?? []) as $section) {
                $content = is_array($section) ? ($section['content'] ?? null) : null;

                foreach (is_string($content) ? explode('</p>', $content) : [] as $paragraph) {
                    $paragraph = $this->plain($paragraph);

                    if (mb_strlen($paragraph) >= self::SHORTEST_ADVICE) {
                        $advice[] = $paragraph;
                    }
                }
            }
        }

        return $advice;
    }

    /** Every text in the value, one after the other: HTML, a block list or a text editor's own document. */
    private function strings(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_array($value) ? implode(' ', array_map($this->strings(...), $value)) : '';
    }

    private function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }
}
