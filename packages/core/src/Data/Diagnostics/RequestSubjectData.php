<?php

declare(strict_types=1);

namespace Capell\Core\Data\Diagnostics;

use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Spatie\LaravelData\Data;

/**
 * Which page or screen a request asked for. It must say nothing about who asked: no address with a record, a token
 * or a search in it, only the name of the route, its pattern, or a page of the site under its own address.
 */
final class RequestSubjectData extends Data
{
    public function __construct(
        public readonly SlowPageKind $kind,
        /** The route name, or another name that stays the same for every request of this page or screen. */
        public readonly string $name,
        /** What to call it where nothing better is known: the page's name, or the pattern of the route's address. */
        public readonly ?string $label = null,
        /** The whole address of a page of the site. A route without parameters needs none. */
        public readonly ?string $link = null,
        public readonly ?int $siteId = null,
        /** A save or another action on the screen, not opening it. */
        public readonly bool $isUpdate = false,
    ) {}

    public function key(): string
    {
        return substr(hash('sha256', implode("\0", [$this->kind->value, $this->name, (string) $this->siteId, (string) $this->link, $this->isUpdate ? 'update' : 'open'])), 0, 40);
    }
}
