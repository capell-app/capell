# What a site sends by itself

This page lists the requests a Capell site makes to other servers without somebody pressing a button at that moment, for your privacy notice or your firewall. Requests that you set up yourself, such as mail, a CDN or webhooks, are in the second table.

<!-- prettier-ignore -->
| Request | When | What is sent | Default |
| --- | --- | --- | --- |
| Look for new versions, to `repo.packagist.org` | Once a week, with the update summary | The names of the Capell packages you have. No site address, version or content. As with any request, Packagist sees your server's IP address. | Off. Turn it on in **Settings**, with **Look for new versions of Capell**, or with `CAPELL_UPDATE_API_ENABLED=true`. |
| Marketplace heartbeat, to `capell.app` | Once a day, and only on a site you have connected to a Capell account | The site's address and webhook address, its installation ID, the Capell version, your extensions and their versions, and the owner's contact details if you filled them in | On once you connect. `CAPELL_MARKETPLACE_HEARTBEAT_SCHEDULED=false` turns it off. |
| Setup milestones, with the heartbeat | Once, after the first `capell:doctor` run that passes in full | The time of that run | Off. `CAPELL_MARKETPLACE_SHARE_SETUP_MILESTONES=true` turns it on. |
| Licence check, to `capell.app` | Once a day, and only with a paid package and a licence key, on a public domain | The site's domain and the licence key | On. `CAPELL_LICENCE_CHECK_SCHEDULED=false` turns it off. |
| Extension catalogue, from `capell.app` | During an install, and when somebody opens a screen that lists extensions to add | Nothing about the site | On |

<!-- prettier-ignore -->
| You set it up | What is sent |
| --- | --- |
| A Google font or another font address in a theme | Each visitor's browser fetches the font from that address, which sees the visitor's IP address. Fonts that come with a theme are served by your own site. |
| A font of your own for the admin panel, set in code | Filament fetches it from `fonts.bunny.net` unless you name another font provider. The admin's own font is served by your site. |
| Cloudflare, Fastly or another CDN | The addresses or cache keys to clear, and your token |
| A host monitor webhook | The warning, to the address you gave |

Pictures of people in the admin are drawn by the site itself. No name or email address goes to an avatar service.

Extensions can make requests of their own. Their documentation names them.

## Related

- [Upgrades](upgrading.md#update-and-security-notices)
- [Configuration](../development/configuration.md)
