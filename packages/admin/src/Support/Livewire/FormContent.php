<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use BackedEnum;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** What a person has in a form, without what the text editors and the open tab add to it by themselves. */
final class FormContent
{
    /** The order of blocks counts: two blocks that changed places are a change. The browser compares in the same way. */
    public static function of(mixed $value): mixed
    {
        if ($value instanceof TemporaryUploadedFile) {
            return $value->getFilename();
        }

        if (! is_array($value)) {
            return $value instanceof BackedEnum ? $value->value : (is_object($value) ? json_encode($value) : $value);
        }

        $kept = [];

        foreach ($value as $key => $item) {
            $content = $key === 'activeTab' || Str::endsWith((string) $key, '_choosing') ? null : self::of($item);

            if ($content !== null) {
                $kept[$key] = $content;
            }
        }

        if (in_array($value['type'] ?? null, ['doc', 'paragraph'], true) && blank($kept['content'] ?? null)) {
            return null;
        }

        if (($kept['attrs'] ?? null) === []) {
            unset($kept['attrs']);
        }

        // Blocks, rows and files are kept under a key each, in their order. The settings of one block have no order.
        if (! array_all($value, static fn (mixed $item, int|string $key): bool => is_array($item) || Str::isUuid($key))) {
            ksort($kept);
        }

        return $kept;
    }
}
