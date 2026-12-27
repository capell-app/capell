# Inertia Bookings Showcase

`capell-app/theme-inertia-bookings` is the first full Inertia theme slice. It shows how a polished booking-business theme can render Capell marketing pages through Inertia and link into the real Bookings appointment request flow.

The theme is for service businesses, clinics, consultants, classes, and appointment-led sites. It does not add theme-owned booking models, migrations, or admin resources.

## Package Set

| Package                                                                | Role                                                                                              |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| `capell-app/bookings`                                                  | Booking services, staff, locations, availability, exceptions, and appointment request submission. |
| `capell-app/inertia`                                                   | Shared Inertia renderer and package route bridge.                                                 |
| `capell-app/inertia-vue-adapter` or `capell-app/inertia-react-adapter` | Client adapter selected by `CAPELL_INERTIA_ADAPTER`.                                              |
| `capell-app/theme-inertia-bookings`                                    | Theme manifest, runtime definition, demo install, and Bookings renderer binding.                  |
| `capell-app/theme-inertia-bookings-vue`                                | Vue components for `Capell/Page` and `Capell/Bookings/Request`.                                   |
| `capell-app/theme-inertia-bookings-react`                              | React components for the same server component contract.                                          |

The extension documentation entry point lives in [Packages and extensions](../packages/catalog.md).

## Install And Enable

The Inertia runtime and its adapters are not on Packagist yet, and the booking theme and its component packs are not published yet, so Composer cannot install this set. Bookings is a paid package, which Composer installs with [paid package access](install-matrix.md#paid-package-access). Once a project has the booking theme, the runtime, the selected adapter, the matching theme component pack and the Bookings package, enable them:

```bash
php artisan capell:package-cache:clear
php artisan capell:package-cache
php artisan capell:extension-install capell-app/bookings --dry-run
php artisan capell:extension-install capell-app/bookings
php artisan capell:extension-install capell-app/inertia
php artisan capell:extension-install capell-app/inertia-vue-adapter
php artisan capell:extension-install capell-app/theme-inertia-bookings
php artisan capell:extension-install capell-app/theme-inertia-bookings-vue
```

For React, make these substitutions in the Vue commands, then set `CAPELL_INERTIA_ADAPTER=react` in `.env`:

| Vue package                             | React package                             |
| --------------------------------------- | ----------------------------------------- |
| `capell-app/inertia-vue-adapter`        | `capell-app/inertia-react-adapter`        |
| `capell-app/theme-inertia-bookings-vue` | `capell-app/theme-inertia-bookings-react` |

After the packages are enabled, activate the theme key `inertia-bookings` through the Theme Library or the install flow. Installing the packages makes the runtime available; selecting the theme is what makes public page requests resolve through `FrontendRuntime::Inertia`.

## Theme Runtime

The theme definition uses `FrontendRuntime::Inertia`. When the theme is active, Capell resolves the page through the normal frontend route, builds the public page payload through the API package Actions, and renders `Capell/Page` through the selected adapter.

Marketing page content stays portable:

- CMS fields store semantic copy and public data;
- Layout Builder widgets carry public widget data;
- theme and adapter packages own the presentation components;
- authoring/admin concerns stay out of public props and rendered output.

## Booking Request Flow

The public `/bookings` flow uses the existing Bookings package, not mock slots:

| Surface              | Implementation                           |
| -------------------- | ---------------------------------------- |
| Booking options      | `BuildPublicBookingRequestOptionsAction` |
| Available slots      | `BuildAvailableBookingSlotsAction`       |
| Public request props | `BuildPublicBookingRequestPropsAction`   |
| Renderer contract    | `PublicBookingRequestRenderer`           |
| Inertia renderer     | `InertiaPublicBookingRequestRenderer`    |
| Submission           | `CreateAppointmentRequestAction`         |

The theme binds `PublicBookingRequestRenderer` to the Inertia renderer. The default Bookings package renderer remains Blade, so existing installs keep their current public form unless the Inertia theme is active.

## Lazy Slot Loading

`BuildPublicBookingRequestPropsAction` can return `slots` as an Inertia optional prop. The request page can load the service/staff/location form first, then request only `slots` through an Inertia partial reload when the visitor changes filters or timezone.

Slot generation respects:

- active services;
- staff and location filters;
- availability windows;
- availability exceptions;
- requested timezone;
- configured public slot interval;
- service duration and capacity rules.

Use Capell lazy widget and fragment endpoints for visitor-triggered panels on marketing pages. Use Inertia optional props for the booking request page's expensive slot data.

## Response Rules

Booking request pages handle visitor intent and should not be cached as static marketing HTML. Keep these response rules:

- `Cache-Control` includes `private` and `no-store`;
- `X-Robots-Tag: noindex, nofollow`;
- validation redirects must preserve normal Laravel form behaviour;
- successful submissions must still go through `CreateAppointmentRequestAction`.

Payments, customer portal, cancellation, and rescheduling are outside this first Inertia slice.

## Demo Install

The showcase demo installer seeds portable content and real booking fixtures:

- CMS pages and Layout Builder widgets;
- booking services;
- staff members;
- locations;
- recurring availability windows;
- one blocked exception.

The demo content should not store theme utility classes or designed markup in editable database fields. Presentation belongs in the theme and adapter components.

## Related guides

- [Capell Inertia runtime](inertia-runtime.md) and [Inertia widgets](inertia-widgets.md) for the contracts this showcase uses.
- [Approved packages](../packages/catalog.md) for the package maturity catalogue.
