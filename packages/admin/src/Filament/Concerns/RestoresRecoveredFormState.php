<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Admin\Support\Editor\StoredHtml\TypedText;
use Capell\Admin\Support\Filament\RecoverableSchemaComponents;
use Capell\Admin\Support\TypedWork\SecretFields;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Restores form state recovered from a scratch draft or a creation recovery. The
 * recovered state can hold another schema shape (stored, list-keyed blocks saved
 * before the content structure or a field changed), so each translation's content
 * is presented and hydrated as a fresh mount would, without reloading the rows
 * from the database: the recovered edits are what the editor asked to restore.
 */
trait RestoresRecoveredFormState
{
    /**
     * Returns false, with the current form untouched and the recovery kept, when
     * the current editor cannot hold the recovered content.
     *
     * @param  array<string, mixed>  $state
     * @param  bool  $isReadByThisForm  whether the form has just read this state itself, and not got it back from a kept copy
     */
    protected function restoreRecoveredFormState(array $state, bool $isReadByThisForm = false): bool
    {
        $current = $this->data;
        $this->data = $isReadByThisForm ? $state : SecretFields::putBack($state, $current ?? [], $this->getSchema('form'));

        unset($this->cachedSchemas['form']);

        $form = $this->getSchema('form');

        if ($form === null) {
            return true;
        }

        foreach (RecoverableSchemaComponents::in($form) as $component) {
            if ($component instanceof TranslationsRepeater && ! $component->hydrateRestoredContent($isReadByThisForm)) {
                $this->data = $current;
                unset($this->cachedSchemas['form']);

                Notification::make('editor-recovery-incompatible')
                    ->warning()
                    ->title(__('capell-admin::scratch_drafts.restore_incompatible'))
                    ->send();

                return false;
            }
        }

        // The step above fills only the content of each row again. Text that a kept copy holds for any other
        // text box was not loaded from the store either, so the editor writes it as well.
        if (! $isReadByThisForm) {
            TypedText::read($this, (string) $form->getStatePath());
        }

        return true;
    }

    /**
     * Kept words name each language by the page's stored row for it. When the page got new rows since, as it does when
     * a workspace goes live, saving would add those languages a second time. So each language takes the row it has now.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function withLanguagesOfRecord(array $state): array
    {
        $repeater = $this->getSchema('form')?->getComponentByStatePath('translations', withHidden: true);

        if (! is_array($state['translations'] ?? null) || ! $repeater instanceof TranslationsRepeater || $repeater->getRelationship() === null) {
            return $state;
        }

        $rows = $repeater->getCachedExistingRecords();
        $keys = $rows->mapWithKeys(static fn (Model $row, string $key): array => [(string) $row->getAttribute('language_id') => $key]);
        $translations = [];

        foreach ($state['translations'] as $key => $words) {
            $language = is_array($words) ? ($words['language_id'] ?? null) : null;
            $rowKey = ! $rows->has($key) && is_scalar($language) ? $keys->get((string) $language) : null;
            // Two tabs for one language both stay, so that nobody's words are dropped here.
            $isFree = $rowKey !== null && ! isset($state['translations'][$rowKey]) && ! isset($translations[$rowKey]);
            $translations[$isFree ? $rowKey : $key] = $words;
        }

        return [...$state, 'translations' => $translations];
    }
}
