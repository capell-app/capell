<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Logging;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

class FrontendLogger
{
    private readonly LoggerInterface $logger;

    private readonly bool $debugEnabled;

    public function __construct()
    {
        $this->logger = $this->resolveLogger();

        $this->debugEnabled = (bool) Config::get('capell-frontend.debug_log');
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        if ($this->debugEnabled) {
            $this->logger->debug($message, $this->context($context));
        }
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->logger->warning($message, $this->context($context));
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->logger->error($message, $this->context($context));
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        if ($this->debugEnabled) {
            $this->logger->info($message, $this->context($context));
        }
    }

    /** @param array<string, mixed> $context */
    public function notice(string $message, array $context = []): void
    {
        if ($this->debugEnabled) {
            $this->logger->notice($message, $this->context($context));
        }
    }

    /** @param array<string, mixed> $context */
    public function log(string $message, array $context = []): void
    {
        $this->info($message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function context(array $context): array
    {
        return $this->appendCallerToContext($context);
    }

    /**
     * Append the place that wrote the entry to the given context.
     * A backtrace frame names the function it is in and the file and line that called it, so the place comes from
     * the last frame inside this logger, and the class and function from the frame after it.
     *
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function appendCallerToContext(array $context): array
    {
        if (array_key_exists('caller', $context)) {
            return $context;
        }

        $calledFrom = null;
        $within = null;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) !== self::class && isset($calledFrom['file'])) {
                $within = $frame;

                break;
            }

            $calledFrom = $frame;
        }

        if (isset($calledFrom['file'])) {
            $context['caller'] = [
                'file' => $calledFrom['file'],
                'line' => $calledFrom['line'] ?? 0,
                'class' => $within['class'] ?? null,
                'function' => $within['function'] ?? null,
            ];
        }

        return $context;
    }

    private function resolveLogger(): LoggerInterface
    {
        return is_array(Config::get('logging.channels.capell'))
            ? Log::channel('capell')
            : Log::getLogger();
    }
}
