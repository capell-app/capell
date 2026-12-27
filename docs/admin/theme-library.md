# Theme Library

The admin theme workflow is **Theme Library -> Customise -> Preview -> Apply**. It replaces the generic theme-record editing habit with one owner/admin flow for installed theme instances, catalogue/local definitions, pending installs, and diagnostics.

**Themes** opens on the theme your visitors see now, shown with your own home page. **Change colours and fonts** opens its editor. Below it are the other themes you can use, each with **Use this theme** and **Preview**. With several websites you first choose which one the screen shows.

**For developers**, at the foot of the screen, opens everything this guide calls the theme library: the counts, the checks, the table with every theme and its actions, **Create custom theme** and **Add installed package**.

Only people who may change themes see the screen.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/theme-library-admin-flow-dark.png">
  <img alt="Theme Library admin workflow" src="../images/generated/admin/theme-library-admin-flow.png">
</picture>

[Light](../images/generated/admin/theme-library-admin-flow.png) · [Dark](../images/generated/admin/theme-library-admin-flow-dark.png)

_The full workflow keeps discovery, customisation, preview, and activation in one admin-owned path._

## What The Page Shows

| Section          | Source                                                                          | What admins do                                                                                           |
| ---------------- | ------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| Installed themes | `themes` records plus registered package definitions                            | Customise, preview, and apply a theme instance.                                                          |
| Available themes | registered `ThemeDefinitionData` entries without a matching `themes.key` record | Use it from the Themes screen, or create it with **For developers → Add installed package**.             |
| Pending installs | Marketplace install intents when the Marketplace table exists                   | See that a theme install is still waiting for Composer/deployment work.                                  |
| Diagnostics      | `ValidateThemeDefinitionAction` output                                          | Find missing renderer, preset, section, asset, preview image, and parent-theme problems before applying. |

The installed themes table is a normal Filament table with compact columns for preview, name/description, active preset, site usage, status, diagnostics, and actions. Diagnostics are shown as a clickable badge; errors block **Apply theme** but do not expand noisy details into the row.

Theme table images prefer package definition data. The admin card image fallback order is:

1. theme media image
2. `admin.editor.image`
3. generated admin image
4. `ThemeDefinitionData::previewImage`
5. initials fallback

## Add Themes

To use a theme that is already there, choose **Use this theme** or **Preview**: Capell sets it up for you. **For developers** offers two more ways:

- **Create custom theme** creates a theme of your own.
- **Add installed package** creates a theme from a package that is already installed, or from a local `ThemeDefinitionData`. For a theme that is not installed yet, the same panel points to the Marketplace.

When you create a theme from a package definition, the first preset is automatically selected as the active preset, so the theme can be customised, previewed, and applied immediately. Creating a theme does not change any site; you still use **Apply theme** to activate it. Themes with diagnostics errors stay blocked until the missing parent, renderer, or preset problem is fixed.

## Customise

Use **Customise** on an installed theme. The slide-over is a guided editor with sections on the left and a sticky sandboxed iframe preview on the right. The preview is built from unsaved form state and only persists when the admin explicitly saves.

Core sections in the editor:

- **Colours**: The colours in use now. A colour you changed has **Back to the theme’s own**.
- **Fonts and corners**: Heading font, body font and how round corners are. The first choice in each list is the theme's own.
- **Header**: Whether it shows, its position and whether it lies over the opening picture.
- **Page**: Page width and the space between cards, or the theme's own controls.
- **Footer**: Whether it shows, and its text.
- **Advanced**: Closed at first. Name, order, key, preset, icon, description, neutral colour, asset and build paths, HTML class, custom CSS and what extensions add.

Only what somebody chooses is stored. Everything else follows the theme and its preset. Saving leaves a value you did not touch as it is stored.

In Foundation, buttons and links have the accent colour. While nobody chose an accent, it follows the primary colour, and the form shows it.

## Preview

Use **Preview** beside a theme to walk through your own site in it. The site's own links stay in the preview, and a bar at the foot of the page says that only you see it. **Use this theme** in that bar takes you back to the question before a switch; the link itself changes nothing. To choose the page or the preset yourself, use the preview action in the table under **For developers**.

Nobody else gets the preview. The link works only for the person it was made for, only while that person may change themes and see the page, and for one hour. Visitors, search engines and stored pages keep the theme in use. The preview has no admin labels or editing tools apart from the bar.

Once satisfied, you can return to customise, change the preset, and preview again—or proceed to **Apply** when ready.

## Apply

**Use this theme** asks first, then switches the website at once. Words, pictures and pages stay, and you can switch back to the theme you had. With several websites it asks which.

**Apply theme** in the table under **For developers** does the same and can also set the theme for new websites. The dialog opens on **Sites I choose**, and a site that is the only one is already chosen.

Applying a theme makes it live for the selected sites and clears the relevant caches automatically. The change takes effect immediately—visitors will see the new theme on their next page load.

| Where to use it        | Effect                                                                                                             |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------ |
| Sites I choose         | Visitors of these sites see the theme. Other sites keep theirs.                                                    |
| Only sites I add later | New sites start with this theme. No site you already have changes. Only admins who manage every site can use this. |

A card says **Active** when one of your sites uses the theme, and **For new sites** when it is the default.

Site-scoped admins can only apply themes to sites they manage.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/generated/admin/theme-customize-preview-apply-dark.png">
  <img alt="Customise, preview, and apply flow" src="../images/generated/admin/theme-customize-preview-apply.png">
</picture>

[Light](../images/generated/admin/theme-customize-preview-apply.png) · [Dark](../images/generated/admin/theme-customize-preview-apply-dark.png)

_The preview uses unsaved admin state; Apply is the separate step that persists the selected scope and invalidates affected caches._

## How it works (developers)

### Customise storage and sections

The customise editor is structured around the theme's metadata schema. Storage keys are:

- Colours and corners: `meta.editor.brand.*` and `meta.editor.surface.*`, and the same values under the theme's key in the `theme_studio.themeOverrides` setting, where the public site, the visual editor and guided setup read and keep them. For Foundation, the primary and the accent colour are kept only in that setting
- Fonts: `meta.editor.tokens.headingFont` and `meta.editor.tokens.bodyFont`
- Icon and description: `admin.editor.*` (active preset in `meta.editor.preset.active`)
- Header: `meta.editor.header.*`
- Page: `meta.editor.surface.*`
- Footer: `meta.editor.footer.*`
- Assets: `meta.editor.assets.paths` and `meta.editor.assets.buildPath`
- Advanced: `meta.editor.advanced.*` for custom CSS and other advanced settings

Blueprint/default/status groups exist in the schema but are not exposed in the main workflow. They can be used in advanced/admin areas for maintainers who need direct schema access.

### Preview generation and signing

Preview URLs are generated by `CreateThemePreviewUrlAction` and signed through the admin preview route. The preview keeps no state: no session flag, cookie or setting says that a preview is on, so the public routes cannot show one. `ThemePreviewController` checks the signature, the person the link names, the right to change the theme, and access to the site and the page on every request. It answers with `Cache-Control: no-store, private` and `X-Robots-Tag: noindex, nofollow`, and the renderer marks the request as a preview, which keeps it out of the render data and fragment caches. `DressThemePreviewAction` adds the bar and keeps links to pages of the site in the preview.

The picture of the home page on the Themes screen is the same preview without the bar, in a frame that cannot run scripts. The browser asks for it once the screen has loaded. If the page cannot be shown, the theme's own picture stays. When a preset is selected, the URL includes a `ThemePreviewSigner` token that resolves only inside the theme runtime for the preview request, allowing preset changes to be checked before saving/applying broadly.

### Apply and caching

`SetActiveThemeForSitesAction` handles both global default and per-site activation. Cache invalidation is managed by:

- `ThemeObserver`: Invalidates frontend surrogate keys for affected sites when the theme is changed.
- `SiteObserver`: Flushes site/theme relation caches and emits frontend surrogate invalidation when a site's theme assignment changes.

## Diagnostics

Run diagnostics from the UI or the command line:

```bash
php artisan capell:themes:validate
php artisan capell:themes:validate default
```

Diagnostics check:

- package definition registration
- installed `themes.key` match
- `themeKey` consistency
- renderer registration
- parent/extends chain
- standard section coverage
- declared frontend assets
- preset availability
- preview image metadata

Warnings mean the theme may still be previewable, but the package author should fix the manifest/registration before release. Errors mean the theme should not be applied until the missing definition or renderer contract is fixed.

## Public Safety

Theme library changes must not change the public-output safety contract. Anonymous/public HTML must not include admin labels, package internals, field paths, model IDs, signed editor URLs, or authoring scripts.

Runtime reads the selected theme, active preset, brand profile, and package definition server-side. Public output receives ordinary frontend HTML and token CSS only.

## Related guides

- [Generated theme images](generated-theme-images.md)
- [Creating custom themes](../packages/creating-custom-themes.md)
