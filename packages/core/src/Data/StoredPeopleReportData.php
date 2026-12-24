<?php

declare(strict_types=1);

namespace Capell\Core\Data;

/** What was, or would be, stored under the name in use. */
final readonly class StoredPeopleReportData
{
    /**
     * @param  array<string, int>  $rows  "table.column" => rows
     * @param  array<string, int>  $doubles  "table.column" => rows that were there under both names
     */
    public function __construct(
        public ?string $name = null,
        public array $rows = [],
        public array $doubles = [],
    ) {}

    /** @return list<string> */
    public function lines(bool $dryRun): array
    {
        $list = static fn (array $counts): string => implode(', ', array_map(static fn (string $column, int $rows): string => sprintf('%s (%d)', $column, $rows), array_keys($counts), $counts));
        $lines = [];

        if ($this->rows !== []) {
            $values = ['columns' => $list($this->rows), 'name' => $this->name];
            $lines[] = (string) ($dryRun ? __('capell-core::message.stored_people_would_rename', $values) : __('capell-core::message.stored_people_renamed', $values));
        }

        if ($this->doubles !== []) {
            $values = ['columns' => $list($this->doubles)];
            $lines[] = (string) ($dryRun ? __('capell-core::message.stored_people_would_merge', $values) : __('capell-core::message.stored_people_merged', $values));
        }

        return $lines;
    }
}
