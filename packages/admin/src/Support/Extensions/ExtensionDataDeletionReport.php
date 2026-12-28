<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Extensions;

use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Closure;

/** What became of the data of each extension that is removed in this request, in words for the person who asked. */
final class ExtensionDataDeletionReport
{
    /** @var array<string, ExtensionDataDeletionEnum> */
    private array $outcomes = [];

    /** @return Closure(ExtensionDataDeletionEnum): void */
    public function recorderFor(string $packageName): Closure
    {
        return function (ExtensionDataDeletionEnum $outcome) use ($packageName): void {
            $this->outcomes[$packageName] = $outcome;
        };
    }

    /** The message of a failure, after what is already gone: the person cannot find that out from the error. */
    public function before(string $message): string
    {
        return trim($this->message() . ' ' . $message);
    }

    /** The message of a success, and then what became of the data. */
    public function after(string $message): string
    {
        return trim($message . ' ' . $this->message());
    }

    private function message(): string
    {
        $deleted = array_keys(array_filter($this->outcomes, static fn (ExtensionDataDeletionEnum $outcome): bool => $outcome->isGone()));
        $partWay = array_keys($this->outcomes, ExtensionDataDeletionEnum::Started, true);
        $left = array_keys($this->outcomes, ExtensionDataDeletionEnum::NoStep, true);

        return implode(' ', array_filter([
            $deleted === [] ? '' : (string) __('capell-admin::message.extension_data_deleted', ['extensions' => implode(', ', $deleted)]),
            $partWay === [] ? '' : (string) __('capell-admin::message.extension_data_part_way', ['extensions' => implode(', ', $partWay)]),
            $left === [] ? '' : (string) __('capell-admin::message.extension_data_left', ['extensions' => implode(', ', $left)]),
        ]));
    }
}
