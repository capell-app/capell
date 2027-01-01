<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;

/**
 * Finds the files that stored text uses: by their own public address, pasted into a page's words, a menu or a setting,
 * or by their number, in the settings of a page, a draft or a copy held for review ({@see PictureInMedia}).
 *
 * The text is read once however many files are asked about, bin included, so the cost follows the amount of text.
 *
 * @internal
 */
final class MediaLinkedInText
{
    /** A slash, or a slash an address holds in encoded form, however many times it was encoded. */
    private const string SLASH = '~\\\\+/|%(?:25)*2F~i';

    private const string UNICODE_ESCAPES = '~\\\\+(u[0-9a-f]{4})~i';

    /** An address ends at a space, a quote or a tag. Brackets may be part of the file's name. */
    private const string ADDRESS = '~[^\x00-\x20"\'<>()\\\\]*/[^\x00-\x20"\'<>\\\\?#/]+~';

    /**
     * When a table cannot be read, any of the files may be linked from it, so all of them are returned.
     *
     * @param  iterable<Media>  $media
     * @param  string|null  $unreadable  set to the table that could not be read
     * @return list<int> the keys of the files that stored text links to
     */
    public static function keysAmong(iterable $media, ?string &$unreadable = null): array
    {
        $media = is_array($media) ? $media : iterator_to_array($media, false);
        $keys = array_values(array_map(static fn (Media $file): int => (int) $file->getKey(), $media));
        $names = self::names($media);

        if ($names === []) {
            return [];
        }

        $found = [];
        $table = null;

        try {
            foreach (StoredText::each($table) as $text) {
                $found += self::keysIn($text, $names) + self::namedIn($text, $keys);
            }
        } catch (Throwable $throwable) {
            report($throwable);
            $unreadable = $table;

            return $keys;
        }

        return array_keys($found);
    }

    /**
     * The records whose text links to the file. A link in a setting, which has no record, is on the site itself, and
     * so is one that cannot be ruled out because a table cannot be read.
     *
     * @return iterable<Model>
     */
    public static function recordsLinkingTo(Media $media): iterable
    {
        $links = self::linksTo([$media], $unreadable);
        $isOnSite = $unreadable !== null;

        foreach ($links[(int) $media->getKey()] ?? [] as $name => $keys) {
            $model = StoredText::modelFor($name);

            if ($model instanceof Model) {
                yield from $model->newQueryWithoutScopes()->whereKey($keys)->get();
            } else {
                $isOnSite = $isOnSite || $name === TableName::physical('settings');
            }
        }

        if ($isOnSite) {
            yield from Site::query()->withoutGlobalScopes()->get();
        }
    }

    /**
     * Where stored text links to each of the files: the rows by table, read once for all of them.
     *
     * @param  iterable<Media>  $media
     * @param  string|null  $unreadable  set to the table that could not be read, or '' when the tables could not be listed, so no file can be ruled out
     * @return array<int, array<string, list<int|string|null>>> only files with a link, by media key
     */
    public static function linksTo(iterable $media, ?string &$unreadable = null): array
    {
        $media = is_array($media) ? $media : iterator_to_array($media, false);
        $keys = array_values(array_map(static fn (Media $file): int => (int) $file->getKey(), $media));
        $names = self::names($media);
        $links = [];
        $table = null;

        if ($names === []) {
            return [];
        }

        try {
            foreach (StoredText::rows($table) as [$row, $text]) {
                foreach (array_keys(self::keysIn($text, $names) + self::namedIn($text, $keys)) as $key) {
                    $links[$key][(string) $table][] = $row;
                }
            }
        } catch (Throwable $throwable) {
            report($throwable);
            // Without a table's name the list of tables could not be made: that rules out no file either.
            $unreadable = $table ?? '';
        }

        return array_map(static fn (array $tables): array => array_map(
            static fn (array $rows): array => array_values(array_unique($rows)),
            $tables,
        ), $links);
    }

    /**
     * @param  array<array-key, Media>  $media
     * @return array<string, array<int, string>> file names without extension, by folder then media key
     */
    private static function names(array $media): array
    {
        $names = [];

        foreach ($media as $file) {
            // A blank record has no folder yet, and no text can link to it.
            if (! $file->exists) {
                continue;
            }

            $paths = PathGeneratorFactory::create($file);

            foreach ([$paths->getPath($file), $paths->getPathForConversions($file), $paths->getPathForResponsiveImages($file)] as $folder) {
                $names[trim($folder, '/')][(int) $file->getKey()] = self::withoutExtension($file->file_name);
            }
        }

        return $names;
    }

    /**
     * @param  array<string, array<int, string>>  $names
     * @return array<int, true>
     */
    private static function keysIn(string $text, array $names): array
    {
        $found = [];

        if (preg_match_all(self::ADDRESS, self::plain($text), $addresses) < 1) {
            return $found;
        }

        foreach (array_unique($addresses[0]) as $address) {
            // An address inside another address is encoded twice.
            foreach (array_unique([$address, rawurldecode($address), rawurldecode(rawurldecode($address))]) as $form) {
                $segments = explode('/', $form);
                $linkedName = self::withoutExtension(array_pop($segments));

                if ($linkedName === '') {
                    continue;
                }

                $folder = '';

                foreach (['', ...array_reverse($segments)] as $segment) {
                    $folder = trim($segment . '/' . $folder, '/');

                    foreach ($names[$folder] ?? [] as $key => $name) {
                        // A smaller copy adds to the file's name, and a space in a name ends the address early.
                        if (str_starts_with($linkedName, $name) || str_starts_with($name, $linkedName)) {
                            $found[$key] = true;
                        }
                    }
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $keys
     * @return array<int, true>
     */
    private static function namedIn(string $text, array $keys): array
    {
        $named = PictureInMedia::namedIn($text);

        return $named === [] ? [] : array_fill_keys(array_intersect($named, $keys), true);
    }

    /** The text as a reader sees it: JSON writes / as \/ and é as \u00e9, and HTML writes & as &amp;. */
    private static function plain(string $text): string
    {
        $text = (string) preg_replace(self::SLASH, '/', $text);

        if (str_contains($text, '\\u') || str_contains($text, '\\U')) {
            $text = (string) preg_replace_callback(
                '~(?:\\\\+u[0-9a-f]{4})+~i',
                static fn (array $escapes): string => (string) (json_decode('"' . preg_replace(self::UNICODE_ESCAPES, '\\\\$1', $escapes[0]) . '"') ?? $escapes[0]),
                $text,
            );
        }

        return str_contains($text, '&') ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5) : $text;
    }

    /** Not pathinfo(), which drops accented letters at the start of a name on some servers. */
    private static function withoutExtension(string $fileName): string
    {
        $dot = strrpos($fileName, '.');

        return $dot === false || $dot === 0 ? $fileName : substr($fileName, 0, $dot);
    }
}
