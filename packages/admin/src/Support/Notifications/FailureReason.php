<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Contracts\Diagnostics\SystemHealthScreen;
use Capell\Admin\Exceptions\RefusedWithoutReasonException;
use Capell\Core\Contracts\TellsPeopleWhy;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Why something was not done, in words for the person at the screen.
 *
 * An expected refusal has a sentence of its own. Anything else is a fault: the person gets a short reference and
 * the log keeps the exception under the same one, so its own text, which can hold SQL, class names and paths,
 * never reaches the screen.
 */
final readonly class FailureReason
{
    /** Under this name the reference stands beside the exception in the log. */
    public const string LOG_KEY = 'capell_reference';

    /** No characters that are read or heard as another one. */
    private const string REFERENCE_CHARACTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private function __construct(
        public string $sentence,
        public ?string $reference = null,
    ) {}

    public static function of(Throwable $throwable): self
    {
        $expected = self::expected($throwable);

        if ($expected !== null) {
            // The person is sent to whoever looks after the site, who then needs to find something in the log.
            report_if($throwable instanceof RefusedWithoutReasonException, $throwable);

            return new self($expected);
        }

        $reference = self::newReference();
        Context::scope(static fn () => report($throwable), [self::LOG_KEY => $reference]);

        return new self((string) __('capell-admin::outcome.reason.fault', ['reference' => $reference]), $reference);
    }

    /** Whether the exception is an answer to what the person asked for, and not a fault. */
    public static function isExpected(Throwable $throwable): bool
    {
        return self::expected($throwable) !== null;
    }

    public static function denied(?string $message = null): string
    {
        return filled($message) ? $message : (string) __('capell-admin::outcome.reason.denied');
    }

    public static function unexplained(): string
    {
        return (string) __('capell-admin::outcome.reason.unexplained');
    }

    /** The sentence for a message body, with a link to System health for a person who may see it. */
    public function toHtml(): string
    {
        $url = $this->reference === null ? null : $this->systemHealthUrl();

        return $url === null
            ? e($this->sentence)
            : sprintf('%s <a href="%s" class="underline">%s</a>', e($this->sentence), e($url), e(__('capell-admin::outcome.open_system_health')));
    }

    private static function expected(Throwable $throwable): ?string
    {
        return match (true) {
            $throwable instanceof TellsPeopleWhy => $throwable->whyForPeople(),
            $throwable instanceof ValidationException => implode(' ', array_unique(Arr::flatten($throwable->errors()))),
            $throwable instanceof AuthorizationException => self::denied(self::ownDenial($throwable)),
            $throwable instanceof RecordsNotFoundException => (string) __('capell-admin::outcome.reason.gone'),
            $throwable instanceof HttpExceptionInterface => match ($throwable->getStatusCode()) {
                401, 403 => self::denied(),
                404 => (string) __('capell-admin::outcome.reason.gone'),
                default => null,
            },
            $throwable instanceof QueryException && self::isStillUsed($throwable) => (string) __('capell-admin::outcome.reason.in_use'),
            self::isBusy($throwable) => (string) __('capell-admin::outcome.reason.busy'),
            default => null,
        };
    }

    /** Laravel's own words for a refusal without a message are English and give no reason. */
    private static function ownDenial(AuthorizationException $exception): ?string
    {
        $message = $exception->response()?->message() ?? $exception->getMessage();

        return $message === 'This action is unauthorized.' ? null : $message;
    }

    /** The database kept a record because another one points to it. */
    private static function isStillUsed(QueryException $exception): bool
    {
        // MySQL and MariaDB have a number for exactly this; the others are told by a delete that broke a foreign key.
        return ($exception->errorInfo[1] ?? null) === 1451
            || (Str::startsWith(Str::lower(ltrim($exception->getSql())), 'delete')
                && (($exception->errorInfo[0] ?? null) === '23503' || Str::contains($exception->getMessage(), 'FOREIGN KEY constraint failed')));
    }

    private static function isBusy(Throwable $throwable): bool
    {
        // Only the database's own words count: another exception may merely mention them.
        return $throwable instanceof PDOException && new ConcurrencyErrorDetector()->causedByConcurrencyError($throwable);
    }

    private static function newReference(): string
    {
        $last = strlen(self::REFERENCE_CHARACTERS) - 1;

        return implode('', array_map(static fn (): string => self::REFERENCE_CHARACTERS[random_int(0, $last)], range(1, 4)));
    }

    private function systemHealthUrl(): ?string
    {
        try {
            foreach (Filament::getCurrentPanel()?->getPages() ?? [] as $page) {
                if (is_subclass_of($page, SystemHealthScreen::class) && $page::canAccess()) {
                    return $page::getUrl();
                }
            }
        } catch (Throwable $throwable) {
            // The link is an extra: the message about the first fault must still arrive.
            report($throwable);
        }

        return null;
    }
}
