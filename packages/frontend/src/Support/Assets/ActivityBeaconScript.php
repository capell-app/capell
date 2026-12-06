<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Assets;

use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Support\Security\CspHashSource;
use Illuminate\Contracts\Routing\UrlGenerator;
use Override;
use RuntimeException;

/**
 * The inline page-view and click counter (see resources/js/activity-beacon.js), with the site's
 * absolute activity URL and its first-party counter setting written in. It is inlined into cached
 * public HTML, so the hash of each variant is offered to hosts that build a hash-based CSP.
 */
final readonly class ActivityBeaconScript implements ProvidesCspHashSources
{
    private const string ENDPOINT_PLACEHOLDER = "'/_capell/activity'";

    private const string COUNTER_PLACEHOLDER = 'const firstPartyCounter = false';

    public function __construct(private UrlGenerator $url) {}

    public function content(bool $firstPartyCounter): string
    {
        return strtr($this->template(), [
            self::ENDPOINT_PLACEHOLDER => $this->endpoint(),
            self::COUNTER_PLACEHOLDER => 'const firstPartyCounter = ' . ($firstPartyCounter ? 'true' : 'false'),
        ]);
    }

    /**
     * Both counter settings are hashed, so a page cached before the setting changed stays
     * authorised until it is rebuilt.
     */
    #[Override]
    public function scriptHashSources(): array
    {
        return array_values(array_unique([
            CspHashSource::forContent($this->content(true)),
            CspHashSource::forContent($this->content(false)),
        ]));
    }

    #[Override]
    public function styleHashSources(): array
    {
        return [];
    }

    private function endpoint(): string
    {
        return json_encode($this->url->to('/_capell/activity'), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    private function template(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/resources/js/activity-beacon.js');

        throw_if(
            ! is_string($source) || substr_count($source, self::ENDPOINT_PLACEHOLDER) !== 1 || substr_count($source, self::COUNTER_PLACEHOLDER) !== 1,
            RuntimeException::class,
            'The Capell activity beacon script is missing from the Frontend package.',
        );

        // The plan renderer escapes any closing script tag in an inline script, so the hash only
        // matches the emitted bytes while the source has none.
        throw_if(stripos($source, '</script') !== false, RuntimeException::class, 'The Capell activity beacon script must not contain a closing script tag.');

        return $source;
    }
}
