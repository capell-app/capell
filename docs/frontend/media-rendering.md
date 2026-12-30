# Media Rendering

The frontend media component renders Capell media records with responsive image URLs, width and height attributes, and localized accessibility metadata.

## Localized Alt Text

When `<x-capell::media>` receives a `Capell\Core\Models\Media` record and no explicit `alt` prop, it resolves metadata for the current frontend language:

```blade
<x-capell::media :media="$page->image" />
```

The component reads `translations.meta.alt` for the active language. If no localized alt text exists, it falls back to the media name.

Pass `alt` explicitly when a component needs context-specific alt text:

```blade
<x-capell::media
    :media="$card->image"
    :alt="$card->image_alt"
/>
```

## Decorative Images

If the localized metadata marks the image as decorative, the component renders `alt=""`. This keeps purely decorative imagery out of the screen-reader reading order while preserving the image visually.

## Captions And Credits

Captions and credits are available from the media model:

```blade
@php ($metadata = $media->localizedMetadata(Frontend::language()))

<figure>
    <x-capell::media :media="$media" />

    @if ($metadata->caption)
        <figcaption>{{ $metadata->caption }}</figcaption>
    @endif
</figure>
```

## Crops

Rendered URLs use generated Spatie conversions when available. Curator remains responsible for its own crop output when configured as the media backend; the frontend component consumes the resulting media URLs rather than duplicating crop logic.

## Videos

_Not in Capell 1.0.100: it comes with the release after it._

`<x-capell::media.film>` prints a place for a video. Prepare it before the view is rendered:

```php
use Capell\Frontend\Actions\BuildVideoPlaceAction;

$film = BuildVideoPlaceAction::run(
    $video,            // the chosen Media, or null
    $site,             // its standard video stands in
    $language,
    title: 'Our bread',
    picture: $picture, // a Media picture for this place
    linkUrl: '/videos',
);
```

```blade
<x-capell::media.film :film="$film" />
```

The video opens in a window over the page and goes on in a small player in the corner; `opensWindow: false` plays it where it is. Without a script the picture is a link to the film.

| Case                            | With a standard video                                         | Without                                                |
| ------------------------------- | ------------------------------------------------------------- | ------------------------------------------------------ |
| No video, or it was deleted     | The standard video                                            | The place's picture, title and link, or nothing        |
| It cannot be reached            | The standard video, and a line with the way to the transcript | Its picture, the message and the way to the transcript |
| YouTube or Vimeo, no answer yet | Play asks first                                               | The same                                               |
| The visitor said no             | The standard video, "Change my choice" and "Watch on YouTube" | Its picture with the same two links                    |

Nothing is asked of YouTube or Vimeo before the visitor's yes: the picture is a copy on the site's own storage. Without a cookie tool, pressing play is the yes. The purposes are `youtube` and `vimeo`; see [privacy consent](../../packages/frontend/docs/privacy-consent.md).

Every visitor gets the same HTML, so it can be stored. A theme changes the look with `--capell-film-radius`, `--capell-film-dark` and `--capell-film-layer`. `<x-capell::media>` and `<x-capell::media.video>` use the same place for a video from YouTube or Vimeo, without a standard video.

## Related guides

- [Frontend](index.md)
- [Frontend guide](guide.md)
- [Public HTML safety contract](public-html-safety.md)
