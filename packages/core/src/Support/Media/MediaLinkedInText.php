<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

/**
 * Finds the files whose own public address somebody pasted into stored text: a page's words, a layout, a section.
 *
 * The text is read once however many files are asked about, bin included, so the cost follows the amount of text.
 *
 * @internal
 */
final class MediaLinkedInText
{
    /** Columns that hold words or blocks written by an editor, on whichever content table has them. */
    private const array TEXT_COLUMNS = ['content', 'meta', 'containers', 'elements', 'custom_css', 'value_text', 'target_url'];

    private const int ROWS_AT_A_TIME = 500;

    /**
     * @param  iterable<Media>  $media
     * @return list<int> the keys of the files that stored text links to
     */
    public static function keysAmong(iterable $media): array
    {
        /** @var array<string, array<int, string>> $names file names without extension, by folder then media key */
        $names = [];

        foreach ($media as $file) {
            $paths = PathGeneratorFactory::create($file);
            $name = pathinfo($file->file_name, PATHINFO_FILENAME);

            foreach ([$paths->getPath($file), $paths->getPathForConversions($file), $paths->getPathForResponsiveImages($file)] as $folder) {
                $names[trim($folder, '/')][(int) $file->getKey()] = $name;
            }
        }

        $found = [];

        if ($names === []) {
            return $found;
        }

        foreach (self::textTables() as $model) {
            foreach (self::storedText($model) as $text) {
                $found += self::keysIn($text, $names);
            }
        }

        return array_keys($found);
    }

    /**
     * @param  array<string, array<int, string>>  $names
     * @return array<int, true>
     */
    private static function keysIn(string $text, array $names): array
    {
        $found = [];

        // Blocks are stored as JSON, which writes a slash as \/.
        if (preg_match_all('~[^\s"\'<>()\\\\]*/[^\s"\'<>()\\\\?#]+~', str_replace('\\/', '/', $text), $addresses) < 1) {
            return $found;
        }

        foreach ($addresses[0] as $address) {
            $segments = explode('/', rawurldecode($address));
            $linkedName = pathinfo(array_pop($segments), PATHINFO_FILENAME);

            if ($linkedName === '') {
                continue;
            }

            $folder = '';

            foreach (['', ...array_reverse($segments)] as $segment) {
                $folder = trim($segment . '/' . $folder, '/');

                foreach ($names[$folder] ?? [] as $key => $name) {
                    // A smaller copy adds to the file's name, and a bracket in a name ends the address early.
                    if (str_starts_with($linkedName, $name) || str_starts_with($name, $linkedName)) {
                        $found[$key] = true;
                    }
                }
            }
        }

        return $found;
    }

    /** @return iterable<string> */
    private static function storedText(Model $model): iterable
    {
        $schema = resolve(RuntimeSchemaState::class);
        $columns = array_values(array_filter(
            self::TEXT_COLUMNS,
            static fn (string $column): bool => $schema->hasColumnOrFail($model->getTable(), $column),
        ));

        if ($columns === []) {
            return;
        }

        $rows = $model->newQueryWithoutScopes()->toBase()
            ->select([$model->getKeyName(), ...$columns])
            ->lazyById(self::ROWS_AT_A_TIME, $model->getKeyName());

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                if (is_string($row->{$column}) && $row->{$column} !== '') {
                    yield $row->{$column};
                }
            }
        }
    }

    /**
     * Core's own content, and every kind of content a package has made known, such as sections and articles.
     *
     * @return list<Model>
     */
    private static function textTables(): array
    {
        $schema = resolve(RuntimeSchemaState::class);
        $tables = [];
        $classes = [
            Translation::class, Page::class, Layout::class, Site::class, Theme::class,
            PagePropertyValue::class, TermPropertyValue::class, ...array_values(Relation::morphMap()),
        ];

        foreach ($classes as $class) {
            if (! is_a($class, Model::class, true)) {
                continue;
            }

            $model = new $class;

            if (! isset($tables[$model->getTable()]) && $schema->hasTableOrFail($model->getTable())) {
                $tables[$model->getTable()] = $model;
            }
        }

        return array_values($tables);
    }
}
