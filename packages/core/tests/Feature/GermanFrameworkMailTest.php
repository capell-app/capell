<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

/** @return list<string> the sentences the framework's own mails ask a translation for */
function frameworkMailSentences(): array
{
    $illuminate = dirname((string) new ReflectionClass(ResetPassword::class)->getFileName(), 3);
    $files = [
        ...File::glob($illuminate . '/Auth/Notifications/*.php'),
        ...File::glob($illuminate . '/Notifications/resources/views/*.blade.php'),
        ...File::glob($illuminate . '/Mail/resources/views/*/*.blade.php'),
    ];
    $sentences = [];

    foreach ($files as $file) {
        $source = File::get($file);
        $tokens = array_values(array_filter(
            PhpToken::tokenize(str_ends_with((string) $file, '.blade.php') ? Blade::compileString($source) : $source),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        foreach ($tokens as $index => $token) {
            if (! $token->is(['get', '__', 'trans'])) {
                continue;
            }

            if (($tokens[$index + 1]->text ?? null) !== '(') {
                continue;
            }

            $sentence = '';

            for ($next = $index + 2; ($tokens[$next] ?? null)?->is([T_CONSTANT_ENCAPSED_STRING, '.']) ?? false; $next++) {
                if ($tokens[$next]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $text = substr($tokens[$next]->text, 1, -1);
                    $sentence .= $tokens[$next]->text[0] === '"' ? stripcslashes($text) : str_replace(["\\'", '\\\\'], ["'", '\\'], $text);
                }
            }

            // Config::get('auth.verification.expire') is a setting and not a sentence.
            if ($sentence !== '' && preg_match('/\A[a-z_]+(?:\.[a-z_]+)+\z/', $sentence) !== 1) {
                $sentences[] = $sentence;
            }
        }
    }

    return array_values(array_unique($sentences));
}

function frameworkMail(): string
{
    return (string) new MailMessage()->line('Zwei neue Anfragen.')->action('Ansehen', 'https://example.test/admin')->render();
}

it("has a German line for every sentence of the framework's own mails", function (): void {
    $sentences = frameworkMailSentences();
    $german = json_decode(File::get(dirname(__DIR__, 2) . '/resources/lang/de.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($sentences)->toContain('Hello!')->toContain('Regards,')->toContain('All rights reserved.')->toContain('Reset Password')
        ->and(array_filter($sentences, static fn (string $sentence): bool => str_contains($sentence, 'having trouble')))->toHaveCount(1)
        ->and(array_values(array_diff($sentences, array_keys($german))))->toBe([]);

    foreach ($german as $sentence => $line) {
        preg_match_all('/:[a-zA-Z]+/', (string) $sentence, $asked);
        preg_match_all('/:[a-zA-Z]+/', (string) $line, $kept);

        expect($kept[0])->toBe($asked[0], $sentence);
    }
});

it("writes the framework's mail in the language of the application", function (): void {
    app()->setLocale('de');

    expect(frameworkMail())->toContain('Guten Tag!')->toContain('Mit freundlichen Grüßen')->toContain('Schaltfläche „Ansehen“')->toContain('Alle Rechte vorbehalten.')
        ->not->toContain('Hello!')->not->toContain('Regards,')->not->toContain('having trouble')->not->toContain('All rights reserved.');

    app()->setLocale('en');

    expect(frameworkMail())->toContain('Hello!')->toContain('Regards,')->toContain('All rights reserved.')
        ->not->toContain('Guten Tag!')->not->toContain('Grüßen');
});

it('writes a password reset in German', function (): void {
    app()->setLocale('de');
    ResetPassword::createUrlUsing(static fn (): string => 'https://example.test/reset');

    try {
        $mail = new ResetPassword('token')->toMail(new User);
    } finally {
        ResetPassword::$createUrlCallback = null;
    }

    expect($mail->subject)->toBe('Passwort zurücksetzen')
        ->and($mail->outroLines[0])->toBe('Der Link gilt ' . config('auth.passwords.' . config('auth.defaults.passwords') . '.expire') . ' Minuten.');
});

it('keeps the words an application chose for itself', function (): void {
    $packages = resolve('translation.loader')->jsonPaths();
    $folder = sys_get_temp_dir() . '/capell-own-words-' . bin2hex(random_bytes(6));
    File::makeDirectory($folder);
    File::put($folder . '/de.json', json_encode(['Hello!' => 'Moin!'], JSON_THROW_ON_ERROR));

    try {
        // The application's own language folder, read by the framework's own loader.
        app()->useLangPath($folder);
        app()->forgetInstance('translation.loader');
        app()->forgetInstance('translator');
        array_map(resolve('translation.loader')->addJsonPath(...), $packages);
        app()->setLocale('de');

        expect(frameworkMail())->toContain('Moin!')->toContain('Mit freundlichen Grüßen')->not->toContain('Guten Tag!');
    } finally {
        File::deleteDirectory($folder);
    }
});
