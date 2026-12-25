<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

/**
 * A page whose type declares `url_params` and that knows which paths below its own address exist.
 * Without it, every path that fills the declared parameters shows the page. With it, a path the
 * page does not answer is not found.
 *
 * @experimental
 */
interface AnswersPathsBelow
{
    /** @param  string  $path  What follows the page's own address, such as `2027-05-01`, without slashes at either end. */
    public function answersPathBelow(string $path): bool;
}
