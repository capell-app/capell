<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Capell\Core\Actions\Install\ResolveUserModelInstructionsAction;
use Capell\Core\Data\Install\UserModelInstructionsData;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * An application's User model before and after its developer follows the lines the install prints. The file is
 * loaded by PHP both times, so lines that do not make a valid class stop the test.
 */
final readonly class PrintedUserModel
{
    /**
     * @param  class-string<User>  $class
     * @param  list<string>  $lines
     */
    private function __construct(public string $class, public array $lines) {}

    /**
     * Declares the model of a source written for App\Models in a namespace of its own, and makes it the application's.
     *
     * @return class-string<User>
     */
    public static function declare(string $directory, string $source): string
    {
        $namespace = 'AcmeUsers' . bin2hex(random_bytes(6));
        $path = $directory . '/' . $namespace . '.php';
        File::put($path, str_replace(['namespace App\\Models;', '\\App\\Models\\'], ['namespace ' . $namespace . ';', '\\' . $namespace . '\\'], $source));

        require $path;

        $model = $namespace . '\\User';
        throw_unless(is_a($model, User::class, true), RuntimeException::class, 'The source does not declare a User model.');
        config()->set('auth.providers.users.model', $model);

        return $model;
    }

    /** Replaces the class line and pastes the rest at the top of the class body, as the lines say. */
    public static function paste(string $directory, string $source): self
    {
        $before = self::declare($directory, $source);
        $instructions = ResolveUserModelInstructionsAction::run(['capell-app/admin']);
        throw_unless($instructions instanceof UserModelInstructionsData, RuntimeException::class, 'The install printed no lines.');

        $lines = $instructions->lines;
        $interface = array_search(__('capell-core::install.user_model.interface'), $lines, true);
        $start = (int) array_search(__('capell-core::install.user_model.body'), $lines, true);
        $end = (int) array_search(__('capell-core::install.user_model.rerun'), $lines, true);
        $body = implode("\n", array_slice($lines, $start + 1, $end - $start - 1));
        $pasted = preg_replace_callback(
            '/^((?:final )?class User\b[^{]*)\{\n/m',
            static fn (array $match): string => ($interface === false ? $match[1] : trim($lines[$interface + 2]) . "\n") . "{\n" . $body . "\n",
            $source,
            1,
            $count,
        );
        throw_unless($count === 1 && is_string($pasted), RuntimeException::class, 'The source has no User class to paste into.');

        // The lines name the application's classes as they were first declared.
        $namespace = substr($before, 0, (int) strrpos($before, '\\'));
        $after = self::declare($directory, str_replace('\\' . $namespace . '\\', '\\App\\Models\\', $pasted));

        return new self($after, $lines);
    }
}
