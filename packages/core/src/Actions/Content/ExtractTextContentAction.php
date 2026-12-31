<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Content;

use Capell\Core\Support\Content\StoredEditorDocument;
use Capell\Core\Support\Json\JsonCodec;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class ExtractTextContentAction
{
    use AsFake;
    use AsObject;

    /** A setting, an address, a colour or an id in a block: "h2", "text-center", "/shop", "https://example.com", "#0F766E". */
    private const string SETTING = '~^(?:[a-z0-9_\-.:/#@?&=%+]*|[a-z][a-z0-9+.\-]*:\S+|#[0-9a-fA-F]{3,8}|[0-9A-Z]{26})$~D';

    /**
     * Extracts plain text from a string, array, or JSON-encoded content.
     * Optionally applies a length limit to the extracted text.
     *
     * The text keeps coded characters such as `&amp;` unless `$decode` asks for the characters themselves.
     * Decoded text may spell out a tag, so whatever prints it has to escape it.
     *
     * A block keeps its settings beside its words. `$withoutSettings` leaves out what is written like a setting, for
     * text that people read. A block's word in small letters alone, such as "roses", goes with them.
     *
     * @param  string|array<mixed>|null  $content
     */
    public function handle(string|array|null $content, ?int $limit = null, bool $decode = false, bool $withoutSettings = false): string
    {
        $text = $this->extract($content, $withoutSettings);

        if ($decode) {
            $text = trim(str_replace("\u{00A0}", ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        if ($limit !== null && $limit > 0) {
            return $this->limitWithoutSplittingWords($text, $limit);
        }

        return $text;
    }

    /**
     * @param  string|array<mixed>|null  $content
     */
    private function extract(string|array|null $content, bool $withoutSettings): string
    {
        if ($content === null) {
            return '';
        }

        // A stored editor document holds words between the names of its parts; only the words are text.
        $content = StoredEditorDocument::asHtml($content);

        if (is_string($content)) {
            $decoded = JsonCodec::decodeArray($content);
            if ($decoded !== []) {
                return $this->extract($decoded['content'] ?? $decoded, $withoutSettings);
            }

            if (in_array(trim($content), ['[]', '{}'], true)) {
                return '';
            }

            return $this->stripTags($content);
        }

        if (($content['type'] ?? null) === 'content') {
            return $this->extract($content['data']['content'] ?? $content['content'] ?? null, $withoutSettings);
        }

        $texts = [];
        $iterator = function (mixed $value, bool $inBlock = false) use (&$texts, &$iterator, $withoutSettings): void {
            if (is_array($value)) {
                if (($value['type'] ?? null) === 'content') {
                    $iterator($value['data']['content'] ?? $value['content'] ?? null);

                    return;
                }

                // A builder block's type names the component, and __capell holds editor
                // state. Neither is page copy, and this text reaches public metadata.
                if (is_string($value['type'] ?? null) && is_array($value['data'] ?? null)) {
                    $iterator($value['data'], true);

                    return;
                }

                foreach ($value as $key => $nestedValue) {
                    if ($key !== '__capell') {
                        $iterator($nestedValue, $inBlock);
                    }
                }

                return;
            }

            if (is_string($value) && ! ($withoutSettings && $inBlock && preg_match(self::SETTING, trim($value)) === 1)) {
                $texts[] = $this->stripTags($value);
            }
        };
        $iterator($content);

        return trim(implode(' ', $texts));
    }

    /** Two blocks, cells or lines are separate words: without a space, "in.</p><p>And" would read "in.And". */
    private function stripTags(string $html): string
    {
        $spaced = preg_replace(
            '~(?<=\S)<(?:br|hr|/?(?:address|article|aside|blockquote|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|li|main|nav|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul))\b[^>]*>(?=\S)~i',
            ' $0',
            $html,
        );

        if ($spaced === null || $spaced === $html) {
            return trim(strip_tags($html));
        }

        return trim((string) preg_replace('/[ \t]{2,}/', ' ', strip_tags($spaced)));
    }

    private function limitWithoutSplittingWords(string $text, int $limit): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $slice = mb_substr($text, 0, $limit);

        // Find the last whitespace position within the slice
        $lastWhitespacePos = $this->mbLastWhitespacePos($slice);

        if ($lastWhitespacePos !== null) {
            return rtrim(mb_substr($slice, 0, $lastWhitespacePos));
        }

        // No whitespace found; return the hard slice (a single long word)
        return rtrim($slice);
    }

    private function mbLastWhitespacePos(string $text): ?int
    {
        $matches = [];
        if (preg_match_all('/\s/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            $last = array_pop($matches[0]);

            return is_array($last) ? $last[1] : null;
        }

        return null;
    }
}
