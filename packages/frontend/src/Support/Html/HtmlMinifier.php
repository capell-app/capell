<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Html;

use Capell\Frontend\Contracts\HtmlMinifier as HtmlMinifierContract;
use voku\helper\HtmlMin;

final class HtmlMinifier implements HtmlMinifierContract
{
    private const string PROTECTED_ATTRIBUTE_TOKEN_PREFIX = 'CAPELL_HTML_MINIFIER_ATTRIBUTE_';

    private const string PROTECTED_BODY_TOKEN_PREFIX = 'CAPELL_HTML_MINIFIER_BODY_';

    private ?HtmlMin $htmlMin = null;

    public function minify(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $protectedBodies = $this->protectScriptAndStyleBodies($html);
        $protectedAttributes = $protectedBodies === null ? null : $this->protectAlpineAttributes($protectedBodies[0]);

        // A regex failure (such as the PCRE backtrack limit on a huge page) leaves nothing safe to
        // minify, so the page is served as it was rather than blank or with broken inline code.
        if ($protectedBodies === null || $protectedAttributes === null) {
            return $html;
        }

        return strtr(strtr($this->htmlMin()->minify($this->spaceAfterDocumentTagNames($protectedAttributes[0])), $protectedAttributes[1]), $protectedBodies[1]);
    }

    /**
     * HtmlMin's parser recognises a document by the literal `<html ` and `<body `. An opening tag
     * whose attributes start on a new line is read as a fragment, and its closing tag is dropped.
     */
    private function spaceAfterDocumentTagNames(string $html): string
    {
        return preg_replace('/<(html|body)\s+/i', '<$1 ', $html) ?? $html;
    }

    private function htmlMin(): HtmlMin
    {
        if ($this->htmlMin instanceof HtmlMin) {
            return $this->htmlMin;
        }

        $htmlMin = new HtmlMin;

        $htmlMin->doOptimizeAttributes(false);
        $htmlMin->doSortHtmlAttributes(false);
        $htmlMin->doSortCssClassNames(false);
        $htmlMin->doRemoveOmittedHtmlTags(false);
        $htmlMin->doRemoveOmittedQuotes(false);
        $htmlMin->doRemoveHttpPrefixFromAttributes(false);
        $htmlMin->doRemoveHttpsPrefixFromAttributes(false);

        return $this->htmlMin = $htmlMin;
    }

    /**
     * A hash-based CSP authorises an inline script or style by the hash of its exact bytes, so the
     * minifier must not trim or rewrite them: each body is set aside and put back as it was.
     *
     * @return array{string, array<string, string>}|null null when the regex fails
     */
    private function protectScriptAndStyleBodies(string $html): ?array
    {
        $protectedBodies = [];

        $html = preg_replace_callback(
            '/(?<open><(?<tag>script|style)\b[^>]*>)(?<body>.*?)(?<close><\/\k<tag>\s*>)/is',
            static function (array $matches) use (&$protectedBodies): string {
                if ($matches['body'] === '') {
                    return $matches[0];
                }

                $token = self::PROTECTED_BODY_TOKEN_PREFIX . count($protectedBodies);
                $protectedBodies[$token] = $matches['body'];

                return $matches['open'] . $token . $matches['close'];
            },
            $html,
        );

        return $html === null ? null : [$html, $protectedBodies];
    }

    /**
     * @return array{string, array<string, string>}|null null when the regex fails
     */
    private function protectAlpineAttributes(string $html): ?array
    {
        $protectedAttributes = [];

        $html = preg_replace_callback(
            '/(?<lead>\s)(?<name>x-[A-Za-z0-9:._-]+|[:@][A-Za-z0-9:._-]+)=(?<quote>["\'])(?<value>.*?)\k<quote>/s',
            static function (array $matches) use (&$protectedAttributes): string {
                $token = self::PROTECTED_ATTRIBUTE_TOKEN_PREFIX . count($protectedAttributes);
                $protectedAttributes[$token] = $matches['value'];

                // Rebuild from the captured parts rather than str_replace()ing
                // the raw value into the match: a value that also occurs inside
                // the attribute name (e.g. value `x` in `x-data="x"`) would
                // otherwise tokenize the name too, and HtmlMin's attribute-name
                // lowercasing then leaves that token unrestorable.
                return $matches['lead'] . $matches['name'] . '=' . $matches['quote'] . $token . $matches['quote'];
            },
            $html,
        );

        return $html === null ? null : [$html, $protectedAttributes];
    }
}
