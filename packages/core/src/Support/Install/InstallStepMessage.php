<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

/**
 * One line of the conversation between the installer and the process that runs a step. Everything else
 * that process prints is ordinary output.
 */
final readonly class InstallStepMessage
{
    public const string STEP = 'step';

    public const string REPORT = 'report';

    public const string ERROR = 'error';

    public const string FINISHED = 'finished';

    public const string FAILED = 'failed';

    private const string MARK = '::capell-install-step:: ';

    /** @param array<string, mixed> $data */
    public function __construct(public string $type, public array $data = []) {}

    public static function parse(string $line): ?self
    {
        if (! str_starts_with($line, self::MARK)) {
            return null;
        }

        $message = json_decode(substr($line, strlen(self::MARK)), true);

        return is_array($message) && is_string($message['type'] ?? null) && is_array($message['data'] ?? null)
            ? new self($message['type'], $message['data'])
            : null;
    }

    public function text(): string
    {
        return is_string($this->data['text'] ?? null) ? $this->data['text'] : '';
    }

    public function toLine(): string
    {
        return self::MARK . json_encode(['type' => $this->type, 'data' => $this->data], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
