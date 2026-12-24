<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

/** The style and script files an admin panel loads, for Core to put in place when an extension adds some. */
interface AdminExtensionFiles
{
    /** Copy every file the panels ask for to where the web server reads it. */
    public function publish(): void;

    /**
     * Files only, never directories.
     *
     * @return list<array{package: string|null, from: string, to: string}> package is the Composer name it was registered under
     */
    public function files(): array;
}
