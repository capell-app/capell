<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Views\Fixtures;

use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Override;

final class FixtureAskAiHeaderMenuItem implements HeaderMenuItem
{
    #[Override]
    public function key(): string
    {
        return 'fixture_ask_ai';
    }

    #[Override]
    public function label(): string
    {
        return 'Fixture Ask AI';
    }

    #[Override]
    public function render(): string
    {
        return '<button type="button" data-fixture-ask-ai>Fixture Ask AI</button>';
    }
}
