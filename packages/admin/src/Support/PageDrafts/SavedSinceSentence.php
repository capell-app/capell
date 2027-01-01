<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Admin\Support\Pages\RecordSaves;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Says who saved a record after the kept words of somebody were typed on it. */
final class SavedSinceSentence
{
    /** @param  array<string, mixed>  $payload  the kept form, with what it says about the record it was opened on */
    public static function for(Model $record, array $payload): ?string
    {
        $version = $payload[PageFormDraftPart::VERSION_KEY] ?? null;
        $savedAt = $payload[PageFormDraftPart::SAVED_AT_KEY] ?? null;

        if (! is_int($version) || ($version === 0 && ! is_int($savedAt))) {
            return null;
        }

        $saves = RecordSaves::since($record, $version, is_int($savedAt) ? $savedAt : 0);
        $state = $payload[PageFormDraftPart::SAVED_STATE_KEY] ?? null;

        // Saved again with the words it had: nothing in it is newer than what was kept.
        if ($saves === [] || ($version === 0 && is_string($state) && RecordSaves::state($record) === $state)) {
            return null;
        }

        // A colleague's save counts more than one's own after it: theirs is what nobody here has seen.
        $others = array_values(array_filter($saves, static fn (array $save): bool => (string) $save['editor'] !== (string) Auth::id()));

        if ($others === []) {
            return (string) __('capell-admin::page_saving.saved_since_own');
        }

        $editor = $others[0]['editor'];

        return (string) __('capell-admin::page_saving.saved_since', [
            'name' => $editor === null
                ? __('capell-admin::scratch_drafts.someone')
                : KeptPageForm::namesOf([Auth::getProvider()->retrieveById($editor)]),
        ]);
    }
}
