<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Activity;

use Capell\Admin\Data\Activity\ReadableChangesData;

/**
 * Says in the words of an editor what changed in the section that a package keeps in the versions of a page, such as
 * "Customer reviews added". Tag the implementation with {@see self::TAG}. Without one, the history says that the section
 * changed and lists what is stored under the technical details.
 */
interface ReadsPackageChanges
{
    public const string TAG = 'capell.admin.reads-package-changes';

    /** The name of the section in the version, as its page state contributor gives it. */
    public function section(): string;

    /** Either side is null when that version was saved before the package kept the section. */
    public function changes(mixed $before, mixed $after): ReadableChangesData;
}
