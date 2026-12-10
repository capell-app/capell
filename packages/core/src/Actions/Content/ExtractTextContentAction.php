<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Content;

use Capell\Core\Support\Json\JsonCodec;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class ExtractTextContentAction
{
    use AsFake;
    use AsObject;

    /**
     * Extracts plain text from a string, array, or JSON-encoded content.
     * Optionally applies a length limit to the extracted text.
     *
     * @param  string|array<mixed>|null  $content
     */
    public function handle(string|array|null $content, ?int $limit = null): string
    {
        $text = $this->extract($content);

        if ($limit !== null && $limit > 0) {
            return $this->limitWithoutSplittingWords($text, $limit);
        }

        return $text;
    }

    /**
     * @param  string|array<mixed>|null  $content
     */
    private function extract(string|array|null $content): string
    {
        if ($content === null) {
            return '';
        }

        if (is_string($content)) {
            $decoded = JsonCodec::decodeArray($content);
            if ($decoded !== []) {
                return $this->extract($decoded['content'] ?? $decoded);
            }

            if (in_array(trim($content), ['[]', '{}'], true)) {
                return '';
            }

            return trim(strip_tags($content));
        }

        if (($content['type'] ?? null) === 'content') {
            return $this->extract($content['data']['content'] ?? $content['content'] ?? null);
        }

        $texts = [];
        $iterator = function (mixed $value) use (&$texts, &$iterator): void {
            if (is_array($value)) {
                if (($value['type'] ?? null) === 'content') {
                    $iterator($value['data']['content'] ?? $value['content'] ?? null);

                    return;
                }

                // A builder block's type names the component, and __capell holds editor
                // state. Neither is page copy, and this text reaches public metadata.
                if (is_string($value['type'] ?? null) && is_array($value['data'] ?? null)) {
                    $iterator($value['data']);

                    return;
                }

                foreach ($value as $key => $nestedValue) {
                    if ($key !== '__capell') {
                        $iterator($nestedValue);
                    }
                }

                return;
            }

            if (is_string($value)) {
                $texts[] = trim(strip_tags($value));
            }
        };
        $iterator($content);

        return trim(implode(' ', $texts));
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
