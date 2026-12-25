# Model URL Cache

![Capell cached model URLs list](../images/generated/admin/html-cache-model-urls.png)

The HTML Cache package remembers which addresses show which records. When a record changes, Capell renews the stored pages that show it and leaves the others alone.

It keeps this in the table `cached_model_urls`: one row for each address and record, with the record's type and ID, the site, domain and language, and when the page was stored. The picture shows that list in the admin.

## How It Is Written

While a page is rendered, HTML Cache notes every record that is read, for each model registered with `CapellCore::registerModels()`. Once the page is ready it writes the rows for its address.

`capell-html-cache.model_event_registration_mode` sets when the rows are written:

| Value      | When                                                        |
| ---------- | ----------------------------------------------------------- |
| `deferred` | After the visitor has received the page. This is the default |
| `async`    | In a queued job, so a queue worker has to run               |
| `sync`     | Before the visitor receives the page                        |

If the rows cannot be written, the page is taken out of the store again, because nothing could renew it later.

## How It Is Used

When a record changes, Capell looks up its type and ID and renews every address that shows it. `capell-html-cache.invalidation.mode` sets how: `instant`, the default, removes those pages from the store. `scheduled` marks them as out of date and makes them again on a schedule.

Every page of a site shows the record of the site itself, so a change to its name, logo or contact details renews all of them.

Some changes empty the whole store. A page that becomes public, for example, can appear in lists and menus that did not show it before, so no row names them.

Frontend Authoring reads the same table when somebody saves a change on the page itself, and renews the same pages.

## Authoring And HTML Cache Safety

Authoring metadata must not be rendered into cached Blade output. Public HTML cache files must never contain authoring HTML, authoring JavaScript, editable markers, model IDs, field paths, labels, selectors, permissions, package names, or signed edit URLs.

Non-admin visitors must be completely unaware that a page editor exists. The page cache must be safe to serve to anonymous users, normal authenticated users, admins, crawlers, and static exports because the cached HTML contains no authoring-specific state.

The authoring package decorates the page after load:

1. The cached page loads normally.
2. The browser posts the current URL to the beacon.
3. The beacon verifies the user is authenticated and has admin access.
4. Only for admins, the beacon returns selector-based editable regions and signed edit URLs.
5. Saving renews every stored page that `cached_model_urls` lists for the edited record.

Anonymous and non-admin beacon responses may include normal beacon data such as CSRF refresh information, but they must not include `editable_regions`, editor URLs, authoring labels, selectors, model class names, record IDs, or field paths.
