# Privacy consent

Every public page defines `window.CapellPrivacy` before any theme or widget script runs. Ask it before you load an embed, set a cookie or send an analytics or marketing signal. A site without a consent manager gets Capell's default runtime; a consent manager such as Privacy Center replaces it with one that records visitors' choices. Your code works the same with either.

## Ask before loading

`CapellPrivacy.allows(name)` takes a category or a named purpose and returns:

| Value   | Meaning                                       | What to do                                  |
| ------- | --------------------------------------------- | ------------------------------------------- |
| `true`  | The visitor, or the site's default, grants it | Load or send.                               |
| `false` | Refused, or refused by an opt-out signal      | Do not load or send.                        |
| `null`  | Nobody has decided, or the name is unknown    | Do not send analytics or marketing signals. |

The categories are `essential`, `functional`, `preferences`, `analytics` and `marketing`. Essential is always `true`.

```js
if (window.CapellPrivacy?.allows('analytics') === true) {
    sendPageView()
}
```

Treat `null` as refused for anything that tracks a visitor. Only `true` sends a signal.

The stable API is these four members, which every runtime provides:

| Member               | Returns                                                                                      |
| -------------------- | -------------------------------------------------------------------------------------------- |
| `allows(name)`       | `true`, `false` or `null`, as above.                                                         |
| `consent()`          | The visitor's choice as `{ id, version, granted }`, or `null` before they choose.            |
| `choose(categories)` | A promise of `true` once the granted categories are recorded, or `false` if they were not.   |
| `open()`             | Nothing; it shows the consent manager's choices, and does nothing without a consent manager. |

Any other property you find on `window.CapellPrivacy` is internal to that runtime and can change without notice.

When a choice changes, the runtime dispatches `capell:privacy-consent-changed` on `document` with the new `consent()` value as `detail`. The default runtime keeps a `choose()` choice for the current page only: it stores nothing, so the next page starts from the site's defaults.

## Gate markup without writing JavaScript

Mark a script or frame with `data-capell-consent` and the runtime loads it once its purpose is granted:

```html
<script
    type="text/plain"
    data-capell-consent="analytics"
    data-type="module"
    src="/analytics.js"
></script>
<iframe
    data-capell-consent="youtube"
    data-src="https://www.youtube-nocookie.com/embed/VIDEO"
    title="Product tour"
></iframe>
```

The script keeps its attributes and nonce; `data-type` becomes its `type`. Content added later is activated when it dispatches `capell:content-ready`, and gated content is activated again after a choice. A frame loads only an `http` or `https` address. Until it loads, the runtime hides the empty frame and shows a short notice before it (`[data-capell-consent-placeholder]`, `role="note"`, in the page's language); when a consent manager is installed the notice also carries a button that opens its choices panel.

## Defaults when no consent manager is installed

The default runtime records nothing and sets no cookie. Configure it in `config/capell.php`:

```php
'privacy' => [
    'first_party_counter' => env('CAPELL_PRIVACY_FIRST_PARTY_COUNTER', true),
    'consent' => [
        'runtime' => env('CAPELL_PRIVACY_CONSENT_RUNTIME', true),
        'defaults' => [
            'functional' => 'undecided',
            'preferences' => 'undecided',
            'analytics' => 'undecided',
            'marketing' => 'undecided',
        ],
        'opt_out_signal_categories' => ['analytics', 'marketing'],
        'purposes' => ['youtube' => 'marketing'],
    ],
],
```

Nobody has been asked, so every optional category starts `undecided` and its gated scripts and frames stay off. Set a category to `granted` only where the site does not need a visitor's consent for it. Each default is `granted`, `denied` or `undecided`; anything else is `undecided`. A Global Privacy Control (`Sec-GPC: 1`, `navigator.globalPrivacyControl`) or Do Not Track (`DNT: 1`) signal refuses the opt-out categories whatever their default. Map each named purpose your package asks about to its category; an unmapped purpose is `null`.

A package declares the purposes it asks about in its `capell.json`, so a site needs no configuration for them:

```json
"privacy": {
    "purposes": { "youtube": "marketing" }
}
```

Capell Frontend declares `youtube` and `vimeo` as `marketing` itself: its video player asks about them before a film loads.

Each purpose maps to `functional`, `preferences`, `analytics` or `marketing`. The manifest validator refuses `essential` (a purpose that never asks), category names and malformed keys. Only enabled packages count. Where two packages map one purpose differently, the stricter category wins, and `capell.privacy.consent.purposes` overrides any package declaration.

A purpose's category decides when it loads. A purpose mapped to `functional` loads without asking wherever the site sets `capell.privacy.consent.defaults.functional` to `granted`, so map an embed that sets cookies or shares visitor data with a third party to `preferences`, `analytics` or `marketing`. Override a package's mapping in `capell.privacy.consent.purposes` if the site needs stricter handling.

| Config key                                         | Environment variable                 | Default                      |
| -------------------------------------------------- | ------------------------------------ | ---------------------------- |
| `capell.privacy.first_party_counter`               | `CAPELL_PRIVACY_FIRST_PARTY_COUNTER` | `true`                       |
| `capell.privacy.consent.runtime`                   | `CAPELL_PRIVACY_CONSENT_RUNTIME`     | `true`                       |
| `capell.privacy.consent.defaults.functional`       | `CAPELL_PRIVACY_CONSENT_FUNCTIONAL`  | `undecided`                  |
| `capell.privacy.consent.defaults.preferences`      | `CAPELL_PRIVACY_CONSENT_PREFERENCES` | `undecided`                  |
| `capell.privacy.consent.defaults.analytics`        | `CAPELL_PRIVACY_CONSENT_ANALYTICS`   | `undecided`                  |
| `capell.privacy.consent.defaults.marketing`        | `CAPELL_PRIVACY_CONSENT_MARKETING`   | `undecided`                  |
| `capell.privacy.consent.opt_out_signal_categories` | None                                 | `['analytics', 'marketing']` |
| `capell.privacy.consent.purposes`                  | None                                 | `[]`                         |

Setting `runtime` to `false` removes the default runtime from every page; widgets then find no `window.CapellPrivacy` unless a consent manager defines it.

## Capell's page-view and click counter

The counter records four things: an aggregate page-view count per page in five-minute buckets (each row is stamped with its bucket start, never the moment of a visit), a daily visitor marker (a truncated HMAC of site, address and user agent that rotates each day), an aggregate click count per page and click name in the same five-minute buckets, and a daily count of where visits arrived from. It sets no cookie. The marker is a pseudonymous visitor identifier, so it is recorded only when `analytics` is granted. The aggregate counts hold no identifier, so `capell.privacy.first_party_counter` (on by default) lets them count while `analytics` is undecided.

| Analytics decision                              | Page-view, click and source counts | Visitor marker |
| ----------------------------------------------- | ---------------------------------- | -------------- |
| Granted                                         | Yes                                | Yes            |
| Undecided                                       | Only with the first-party counter  | No             |
| Refused, Global Privacy Control or Do Not Track | No                                 | No             |
| Unreadable: no runtime, or the provider fails   | No                                 | No             |

The browser and the collection endpoint each apply this table, so a forged beacon still gets no visitor marker without granted analytics. Both treat a Global Privacy Control or Do Not Track signal as a refusal even when a consent manager reports analytics as granted. The browser reads consent again before each batch of clicks, so a refusal given after the page loaded stops the clicks still waiting to be sent.

### What a click records

Link text, button labels and form values can hold personal data, so the counter never reads them. A click on a link, button or submit input is recorded as a name that says where it went or which control it was:

| Clicked                                            | Name recorded                                                                                       |
| -------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| A link to one of the site's own pages              | Its path, without the query string or fragment                                                      |
| A link to another site                             | `external:` and the hostname, lowercased (punycode for international names); no path, port or query |
| An email or phone link                             | `mailto` or `tel`, without the address or number                                                    |
| Any other link, including other same-site paths    | `link`                                                                                              |
| A button or a submit or button input               | `button`                                                                                            |
| A control on or inside `data-capell-track="label"` | `track:label`                                                                                       |

A `data-capell-track` label is a slug a theme or template developer sets on a control in its markup, such as `hero-signup`. Rich text cannot carry one: the sanitiser keeps only `href` and `title` on links and strips every other attribute. A label must use lowercase letters, digits and hyphens, contain at least one letter, start and end with a letter or digit, and be at most 64 characters. A label without a letter, such as `42`, has the shape of a record ID, so the endpoint refuses it and the public HTML safety check reports it as a leak, as it does any other label outside the format. A click on a control whose label breaks that format is not sent, and the browser console says which label was ignored and why, so fix the label rather than losing its clicks. Do not put visitor data in a label. Clicks on anything else are not recorded, including clicks on text inside a labelled wrapper. No coordinates, selectors, element IDs or visitor identifiers are sent, and a click writes no visitor marker even when analytics is granted.

The browser sends clicks in batches of at most 20, when a batch fills and when the page is hidden, closed or replaced by a Livewire navigation. Each click keeps the path of the page it happened on, so a Livewire `wire:navigate` page change neither moves nor repeats it. The endpoint refuses a batch over 20 names and drops any name a genuine beacon could never send: a host must be a valid hostname (letters, digits, hyphens and dots, each label at most 63 characters, at most 253 in all) and a label must follow the slug format above. It records only clicks on pages Capell serves. It records a same-site path only when it is the address of one of the site's pages, because any other path, such as a password-reset link or a profile address, can carry a token or a person's name. A real host too long to store is counted as `link`. Once a page has gathered 100 different click names in a five-minute bucket, the endpoint counts only the names it already holds, so a forged beacon cannot keep adding new ones. Raw buckets are pruned after the activity retention window (one day by default), after being rolled into a daily click total per site and language and a daily count per page and click name. The daily counts keep at most 200 page addresses and 200 click names per site, language and day, the busiest first, and count the rest under `(other)`. They are pruned with the daily metric rollups, after `capell.analytics.daily_rollup_retention_days` (365 by default). A search term is never kept in them: it is free text a visitor typed, so it is gone once its raw buckets are pruned. The dashboard's top pages, trending pages and top clicks read the daily counts for days already rolled up and the raw buckets for the rest, so they cover the whole period.

### What a source records

A document's first page view also says where the visit arrived from, so the dashboard can show which sites and campaigns bring visitors. Later page views in the same document, including Livewire `wire:navigate` page changes, send none, and neither does a reload or a step back or forward, because each is the same visit. A source is recorded only alongside a page view this table allows, as a daily total per site, language and UTC day, with no visitor marker and nothing that links it to a visitor:

| Source   | Sent                                                                       | Recorded as                                                    |
| -------- | -------------------------------------------------------------------------- | -------------------------------------------------------------- |
| Referrer | The referring page's hostname, when it is another public site              | The hostname, such as `news.example.com`                       |
| Campaign | The landing address's `utm_source`, `utm_medium` and `utm_campaign` values | `source`, `medium` and `campaign`, each lowercased and trimmed |

The referring page's path and query are never sent, and nor is anything else in the landing address. The endpoint ignores a referrer that is the requested host or one of the site's own domains, with or without `www.`. The endpoint decides which referrers are stored, and drops one that names a machine or a private network rather than a site: a name with no dot (such as `localhost` or a computer's name); a name whose top-level domain is not delegated in the DNS root zone (such as `.local`, `.lan`, `.home`, `.corp`, `.internal` or `.localdomain`), which also covers an IP address; a name under `.arpa`; and a name carrying an IP address, such as `10.0.0.5.nip.io`. A trailing dot is removed. The beacon already leaves out a name with no dot, one with an IP address, and one ending in `.local`, `.localhost`, `.lan`, `.home`, `.corp`, `.internal`, `.localdomain`, `.intranet`, `.test`, `.example`, `.invalid`, `.onion` or `.arpa`, so those names never leave the browser. Any other name is sent, and the endpoint applies the rules above. A private name under a real top-level domain, such as a home router's `fritz.box`, cannot be told apart from a public site by its name and is recorded. The endpoint drops a campaign value longer than 60 characters, one with characters other than letters, digits, spaces, dots, underscores, plus signs and hyphens, and one with five digits in a row or ten in all, as in an account, order or phone number. The character rule stops an email address (`@`) and a full web address (`:` and `/`). These rules check only characters and digits, not meaning: a person's name, or a bare domain such as `example.com`, made of allowed characters is recorded as it was sent. Do not put personal data in `utm_` values, such as a recipient's name or email address in an email campaign's links. A campaign whose `utm_source` is dropped is not recorded; a dropped medium or campaign is recorded as empty. A visit with no referrer and no campaign records no source, so the dashboard does not guess at direct visits. Once a site has gathered 200 different names of one kind in a UTC day for a language, new names count under `(other)`, so a forged beacon cannot keep adding them. Once a UTC day is over, a referrer or campaign name that brought fewer than three arrivals that day also counts under `(other)`. The counts have no visitor link, so the rule counts arrivals rather than people: one person who arrives three times from the same name keeps it. A rare name is the likeliest to point to one person, such as a personal site or a campaign made for one recipient, and the daily counts are kept for a year. The dashboard's live view sums the page-view counts of the current five-minute bucket and the two before it, so it covers the last 10 to 15 minutes; it counts page views, not people, and reads no visitor marker. Daily source counts are pruned with the daily metric rollups, after `capell.analytics.daily_rollup_retention_days` (365 by default).

## Content Security Policy

The default runtime is a same-origin script without a nonce, because cached HTML cannot carry a per-request one. A policy that allows `'self'` scripts runs it. A nonce-only policy (for example `script-src 'nonce-…' 'strict-dynamic'`) blocks it: `window.CapellPrivacy` is then undefined, gated scripts and frames stay off, and the page-view and click counter sends nothing because it cannot read consent. Add `'self'`, or a consent manager whose runtime your policy allows.

## Decide on the server

Resolve `Capell\Core\Contracts\Privacy\ConsentDecisionProvider` and call `decide($purposeOrCategory, $request)`. It returns a `ConsentDecision` (`Granted`, `Denied` or `Undecided`); send a signal only for `Granted`.

The server decision reads the request, so use it only in responses that are never cached, such as a tracking endpoint. Public HTML is cached and shared between visitors: never vary page output on a consent decision. Let the browser runtime decide instead.

## Decide later, without a request

Queued work, such as a server-side analytics send, has no request to read. Store the visitor's consent subject from `Capell\Core\Contracts\Privacy\IdentifiesConsentSubject` when you queue the work. Immediately before the work acts, resolve `Capell\Core\Contracts\Privacy\ConsentDecisionLookup` and call `decisionFor($subject, $category, $siteId)` with the site the work belongs to. Act only on `Granted`. Without a consent manager, Core's lookup answers `Undecided` for every subject, so the work does nothing.

A consent manager that records decisions binds its own lookup. It answers from that site's stored records and treats a decision made under an older version of that site's consent policy as `Undecided`. A consent cookie can be shared by several sites on one host, so a decision recorded on one site never answers for another.

## Replace the provider

A consent manager binds its own `ConsentDecisionProvider` in its service provider and renders its own `window.CapellPrivacy` runtime at `RenderHookLocation::HeadOpen` with a priority below 5. The default runtime then sees the existing object and leaves it in place. Its provider and runtime should refuse the categories in `capell.privacy.consent.opt_out_signal_categories` under a Global Privacy Control or Do Not Track signal and treat an undecided category as not granted, as Core's do.

The runtime fragment is cached with the page. Keep it free of request state: render the configuration as JSON in a `<script type="application/json">` element and load the code from a same-origin, versioned script URL. The configuration element is data, which a Content Security Policy does not block. Set no consent cookie on a page response. A cookie the consent manager sets from its own endpoint must stay host-only unless the site configures a domain for it. Build that cookie with `Symfony\Component\HttpFoundation\Cookie::create()` and a `null` domain rather than `cookie()`: Laravel's cookie jar substitutes `config('session.domain')` for a `null` domain, which shares the cookie with every subdomain.
