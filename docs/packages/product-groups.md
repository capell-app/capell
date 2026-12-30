# Package Product Groups

Capell packages are grouped by customer-facing value, not by internal implementation detail. The Composer package names remain stable, while package manifests expose `product.group`, `product.tier`, and `product.bundle` for catalogue, marketplace, and pricing screens.

## Free Foundation

The free Capell CMS starts with Core, Admin, Frontend and Marketplace. The table shows free Capell packages that cover common CMS needs. Each catalogue listing shows its current product group and tier.

| Package            | Composer name                   | Why it is free                                                                                                        |
| ------------------ | ------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| Blog               | `capell-app/blog`               | Articles, archives, RSS-style content, and basic publishing belong in the baseline.                                   |
| Navigation         | `capell-app/navigation`         | Header, footer, and sidebar menus are foundational.                                                                   |
| Tags               | `capell-app/tags`               | Shared taxonomy supports normal content organisation.                                                                 |
| Address            | `capell-app/address`            | Country and address fields are common site data.                                                                      |
| Socials            | `capell-app/socials`            | Trusted site-scoped social profiles and accessible follow/share links are a baseline public-site capability.          |
| Media Library      | `capell-app/media-library`      | Media management is foundational, even when a project chooses Curator over Spatie MediaLibrary.                       |
| Site Stats         | `capell-app/site-stats`         | Privacy-safe page and site totals provide useful growth trends without adding visitor tracking.                       |
| Frontend Authoring | `capell-app/frontend-authoring` | Admin-only in-page editing is a baseline authoring convenience, but public visitors must never receive editor markup. |
| Frontend Default   | `capell-app/frontend`           | Every install gets a minimal working frontend theme fallback without a separate theme package.                        |

## Paid Groups

Paid groups are capabilities that save operational time, reduce publishing risk, or support commercial workflows.

Which packages are paid changes over time, so this page does not list them. The `product` block of a package's `capell.json` gives its group, bundle key and tier, and its page in the [extension catalogue](https://capell.app/extensions) gives the price.

## Manifest Fields

Every first-party `capell.json` should include these fields:

```json
{
    "product": {
        "group": "Capell Operations",
        "tier": "premium",
        "bundle": "operations"
    }
}
```

Use `product.tier: "free"` for free packages. Use `product.tier: "premium"` for paid packages.

The `product.bundle` value is a stable machine key. The `product.group` value is display copy and may appear in marketplace, installer, and documentation surfaces.

## Compatibility Rule

Do not rename existing Composer packages just to change commercial grouping. Keep package names, namespaces, database tables, commands, and config keys stable unless there is a separate technical reason to migrate them.

The grouping layer lets `capell-app/migration-assistant`, `capell-app/diagnostics`, `capell-app/site-monitor`, and `capell-app/login-audit` sell together as **Capell Operations** without forcing a risky code-level merge.
