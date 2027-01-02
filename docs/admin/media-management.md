# Media management

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-media-list-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-media-list.png" alt="Media library with file type, size, owner, usage, and management actions">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-media-list.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-media-list-dark.png)

Manage images and files for your sites from **Media** in the admin sidebar.

## Upload a file

1. Open **Media**.
2. Choose **Add media** (**Upload files** up to Capell 1.0.100), select a file, and choose its site in **Attach to site**.
3. Submit the action and wait for the upload success notification. The file is now available to attach to pages and components; uploading alone does not place it on a public page.

Uploaded files are served from your site's own address, so Capell refuses types a browser would run as a page: HTML, XML and script files, and any file type not on the allowed list. An SVG is stored only when it is a plain drawing. If an SVG is refused, export it again from your design tool without scripts, embedded HTML or interactivity. To allow another file type, a developer adds its extension to [`capell.media.uploads.allowed_extensions`](../development/configuration.md#core-config).

## Use a picture on a page or a site

_Not in Capell 1.0.100: it comes with the release after it._

1. Open the page and choose **Add image**. For a site, open it under **Sites** and go to its logo, its logo for dark backgrounds or its share picture.
2. Press **Choose a picture**. The window shows the pictures of this site, newest first. Type part of a name to find one.
3. Choose a card, or add a file under **Upload a new picture**, and press **Use picture**.
4. Save.

**Use picture** adds your upload to **Media**, and it stays there also if you then leave the page without saving. To choose from **Media** after all, take the upload away again in the window. **Change** opens the same window. **Remove** takes the picture off this page or site only; it stays in **Media**.

What you see is that one picture, not a copy, with the description and caption it has in **Media**. Several pages can use it. When you replace the file in **Media**, all of them show the new one. A picture that is used somewhere cannot be deleted there.

- Each site has its own pictures. The window never shows those of another site, and not a private file.
- You need the right to see **Media** to choose, and the right to add to **Media** to upload in the window. Without the first one you can still upload a picture for the page itself.
- A picture that was uploaded straight to a page or a site earlier stays there and still shows. It is not in the window. If you choose one from **Media** instead, the earlier one is kept, and shows again when you remove the one from **Media**.
- A new site has no pictures yet. Save it first, then choose its logo.
- With an extension that brings its own library, its picker stands below, under **Pictures in the library of the extension**. A picture chosen from **Media** comes first.

## Add alt text and captions (per language)

1. Open a media item using **Manage media**.
2. In **Details for each language**, choose **Add details for another language** if needed and select a **Language** for each entry.
3. Fill **Alt text** (a short description of the image), and optionally caption and credit.
4. Mark an image **Decorative image** only when it adds no information — this leaves the alt text empty on purpose so screen readers skip it.
5. Repeat for each language you will publish, then save.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-media-edit-localized-metadata-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-media-edit-localized-metadata.png" alt="Example media metadata form with localized alt text, caption, credit, and decorative controls">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-media-edit-localized-metadata.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-media-edit-localized-metadata-dark.png)

## Videos

_Not in Capell 1.0.100: it comes with the release after it._

Upload a video or paste a link from YouTube, Vimeo or to a video file. The title and picture of a YouTube or Vimeo video are copied when you add it. The library shows how long an uploaded or Vimeo video plays. An uploaded video can be opened by anyone who has its address, also before a page shows it.

Open a video to write, for each language, its title, what it shows, what is said and its chapters, and to add captions as a `.vtt` or `.srt` file of up to 1 MB. A captions file with anything but text in it is refused. **Fill in from the captions** writes the transcript for you. The picture and the day it was filmed are the same in every language.

### The standard video of a site

Under **Sites**, open a site and choose a **Standard video**. Visitors see it where a video is missing, was deleted or cannot be played, and where they said no to YouTube or Vimeo. You can choose another one for a language. Only uploaded videos and links to a video file from the site's own library can be chosen, and not a file on YouTube's or Vimeo's own servers. A chosen video that is deleted counts as none, and the site's form says so.

## Set a focal point or crop

- When the active [media backend](../development/configuration.md#core-config) supports it, open the item and drag the focal point so automatic crops keep the important part of the image in frame. (The backend is set by `CAPELL_MEDIA_BACKEND`; the default backend may not expose cropping.)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../../packages/admin/docs/images/screenshots/admin-media-edit-focal-point-dark.png">
  <img src="../../packages/admin/docs/images/screenshots/admin-media-edit-focal-point.png" alt="Media crop tab with the focal-point editor for supported backends">
</picture>

[Light](../../packages/admin/docs/images/screenshots/admin-media-edit-focal-point.png) · [Dark](../../packages/admin/docs/images/screenshots/admin-media-edit-focal-point-dark.png)

## AI actions

If your site has the Media AI package, the media item also offers AI actions such as suggesting alt text. Review every suggestion before saving.

## Replace or delete a file

A file that visitors see is replaced, edited or deleted by somebody who can publish where it is shown. For anybody else it opens for reading and names people to ask.

1. Open the existing media record and choose the replace-upload action.
2. Select the replacement file and confirm the action.
3. Verify the success notification, then review the existing metadata and uses before leaving the record.

[![Media list after a successful replacement upload](../../packages/admin/docs/images/screenshots/06-media-replace-upload.png)](../../packages/admin/docs/images/screenshots/06-media-replace-upload.png)

_Replacement keeps the media record and its relationships while swapping the underlying file; the success notification confirms the upload completed._

Replacement also keeps the original filename and public URLs, even if the upload
has a different name. Choose a file with the same MIME type; a different media type
requires a new asset so existing URLs retain their content-type contract. Bytes and
conversions are staged in a private workspace before the original files change,
and a failed write or metadata save restores the previous file set. If storage
also prevents recovery, the failure report identifies the private backups and
recovery manifest for an operator to restore before retrying.
If database rollback fails, file recovery still runs and the private backups are
retained so an operator can check the database outcome before retrying. The
original replacement failure and the rollback failure are both reported.

A cleanup warning after a successful replacement means the replacement is already
live. Do not replace it again: an administrator should remove the retained private
workspace after checking the failure report. Cleanup errors never replace the
original exception from a failed replacement.

- A file in use cannot be deleted: **Media** lists the pages that use it. Earlier versions of pages are not checked, so one that shows the file would lose the picture.

## Limits

- Allowed file types and size limits come from your media configuration and host upload limits (`upload_max_filesize`, `post_max_size`). Ask your developer if an upload is rejected.
- Most films need 50 MB or more. While the site takes less, **Add media** says so. In **Settings → Site health**, open **Nothing to do** at the end: **Upload size** names each setting to raise, with its value now: `upload_max_filesize` and `post_max_size` in `php.ini`, or `media-library.max_file_size`, `livewire.temporary_file_upload.rules` and `files.max_upload_mb` in the configuration. A pasted link needs none of them.
- The picture field on a page and **Replace file** say how large a file can be. Every upload box refuses a JPG, PNG, GIF or WebP file that does not open as a picture, and says so.
- A photo that is over the limit is made smaller in the browser before it is sent, and turned the right way up. Its long side is then at most 2,560 pixels, and it arrives as a JPEG. This holds for texts, page and article pictures and **Media**. A picture that fits is not touched. GIF, SVG, AVIF and pictures one can see through are never changed: one that is too large is refused with its size, the limit and what to do.
- A photo added to a page's text, with **Add image** or by pasting or dropping it, is checked before it is sent. The limit is the smallest of the host upload limits, Livewire's temporary upload rule (12 MB unless changed) and `files.max_upload_mb`.

## How it works (developers)

Media AI actions come from the optional Media AI package. Admin only supplies the extension surface, so the default media surface works without the package. Package documentation should show an action only after its capture contract opens or waits for that action explicitly.

A page names a picture of Media in `meta.image_media_id`, a key of Core's `media` table. `meta.image_id` is a key in the library of a package that brings its own media model. Both count from 1, so never look one up in the other table. A site does the same with `meta.logo_media_id`, `meta.logo_inverted_media_id` and `meta.image_media_id`. Read `$page->image`, `$site->logo`, `$site->logoInverted` or `$site->image`: it takes the picture of Media first, then the package's, then the record's own upload, and only one that a visitor may see.

A form offers the window with `ImageSourcePicker::make('image')->sourceStatePath('meta.image_source')->choosesFromMedia()`. Use it for a site, or for a record that belongs to a site, and run `KeepPictureOnItsSiteAction` when the record is saved, so that a number of another site is never stored.

Localized media metadata (alt text, captions, credits, decorative flag) is stored on the shared polymorphic `translations` table in the translation `meta` JSON column. The active backend is resolved from `capell.media.backend` (`CAPELL_MEDIA_BACKEND`, default `spatie`). Render media in Blade with `<x-capell::media>` so output stays on the public-safety contract.
