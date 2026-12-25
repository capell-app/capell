<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Activity;

/**
 * Gives a package's fields the names an editor knows, for the lists of changes in the History of a
 * page and of other records. Tag the implementation with {@see self::TAG}. A field without a name is
 * read from its key: `hero_text` becomes "Hero text".
 */
interface NamesChangedFields
{
    public const string TAG = 'capell.admin.names-changed-fields';

    /**
     * The path of a field in the record, such as `meta.show_hero`, and its label in the form. A field that
     * each language has starts with `translations.`, such as `translations.meta.hero`.
     *
     * @param  string  $modelClass  the class of the record that changed
     * @return array<string, string>
     */
    public function changedFieldNames(string $modelClass): array;
}
