<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\OpenInBrowserAction;
use Illuminate\Support\Facades\Process;

it('passes the address as an argument, never as part of the shell script', function (): void {
    Process::fake();
    $url = 'http://localhost:8000/admin/sign-in-link?token=abc&signature=$(touch /tmp/nope)';

    OpenInBrowserAction::run($url, 0);

    Process::assertRan(fn ($process): bool => is_array($process->command)
        && $process->command[5] === $url
        && ! str_contains($process->command[2], $url));
});
