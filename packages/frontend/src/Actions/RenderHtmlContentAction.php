<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Support\Content\StoredEditorDocument;
use Capell\Frontend\Support\SafeHtml;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Stringable;

/**
 * @method static SafeHtml run(mixed $content, array $context = [])
 */
class RenderHtmlContentAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $context
     */
    public function handle(mixed $content, array $context = []): SafeHtml
    {
        // Every theme's content view prints text through here, so a stored editor document is read here.
        // An old copy stored a hero text as the document itself, which themes pass on as an array.
        $content = StoredEditorDocument::asHtml($content);
        $content = is_scalar($content) || $content instanceof Stringable ? (string) $content : '';

        return SafeHtml::sanitize(
            $this->interpolateTokens($content, $context),
            fn (string $html): string => resolve(SanitizesPublicHtml::class)->sanitize($html, HtmlSanitizerProfile::RichText),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function interpolateTokens(string $content, array $context): string
    {
        if ($context === []) {
            return $content;
        }

        return preg_replace_callback(
            '/\{\{\s*([A-Za-z]\w*(?:\.[A-Za-z]\w*)*)\s*\}\}/',
            function (array $matches) use ($context): string {
                [$found, $value] = $this->contextValue($context, $matches[1]);

                return $found && (is_scalar($value) || $value === null) ? (string) $value : $matches[0];
            },
            $content,
        ) ?? $content;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: bool, 1: mixed}
     */
    private function contextValue(array $context, string $path): array
    {
        $value = $context;

        foreach (explode('.', $path) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];

                continue;
            }

            return [false, null];
        }

        return [true, $value];
    }
}
