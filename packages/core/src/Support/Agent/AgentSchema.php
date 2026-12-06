<?php

declare(strict_types=1);

namespace Capell\Core\Support\Agent;

/**
 * The Capell Agent Schema version every public agent surface reports (packages/core/docs/agent-schema.md).
 *
 * v1 is stable. Additive changes (an optional field, endpoint, tool or error case) keep this
 * version; removing, renaming or changing the type or meaning of anything a client reads needs
 * version 2 under /agent/v2, with /agent/v1 kept for at least one Core major release.
 */
final class AgentSchema
{
    public const int VERSION = 1;

    public const string CONTEXT_URL = 'https://capell.app/agent-schema/version';

    /**
     * The envelope every /agent/v1 list endpoint returns.
     *
     * @param  array<int, mixed>  $data
     * @return array{capellAgentSchema: int, data: array<int, mixed>, links: array{next: string|null, previous: string|null}}
     */
    public static function envelope(array $data, ?string $next, ?string $previous): array
    {
        return [
            'capellAgentSchema' => self::VERSION,
            'data' => $data,
            'links' => ['next' => $next, 'previous' => $previous],
        ];
    }
}
