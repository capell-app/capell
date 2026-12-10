# Go live

Put the site on a public domain. This is the fifth getting-started page: [install](install.md), [first page](create-your-first-page.md), [your theme](your-theme.md), [a widget](add-a-widget.md), **go live**.

[Going live](../operations/going-live.md) has the server detail for each step.

1. [Choose a hosting shape](../operations/going-live.md#choose-a-hosting-shape) and set `CAPELL_RELEASE_ROOT_MODE`. On read-only or atomic releases, install extensions and build assets at deploy time.
2. Make DNS, `APP_URL` and the Site's domain in Admin agree, and [serve HTTPS](../operations/going-live.md#terminate-tls). Behind a proxy or CDN, [configure trusted proxies](../operations/going-live.md#behind-a-proxy-or-cdn).
3. Keep a [queue worker and the scheduler](../operations/going-live.md#keep-the-queue-and-scheduler-running) running.
4. Build the frontend assets as part of the deployment (a starter-kit project's `scripts/deploy.sh` already runs this after `npm ci`):

    ```bash
    php artisan capell:frontend-after-install --apply --no-interaction
    ```

5. Back up the database and media, and [prove a restore](../operations/backups.md).
6. On the server, check the application:

    ```bash
    php artisan capell:doctor
    ```

7. From outside, open a published page over HTTPS, sign in to Admin and check that Pages is styled.

Using a deployment tool? See [Deploy recipes](../operations/deploy-recipes.md). A starter-kit project ships `scripts/deploy.sh`.

## Next steps

- [Operations](../operations/index.md) for upgrades, health and troubleshooting.
