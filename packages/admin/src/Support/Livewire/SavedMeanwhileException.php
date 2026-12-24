<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use RuntimeException;

/** What a form was about to save over changed after the form looked at it; see StoppedSave. */
final class SavedMeanwhileException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The save was undone, because what it would replace was saved a moment ago.');
    }
}
