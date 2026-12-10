# Install Matrix

Use this page to choose the right install path. For the full walkthrough, use the [install guide](install.md).

| Situation                     | Use                                                                             | Notes                                                                        |
| ----------------------------- | ------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| New project with a working site | [Install guide: starter kit](install.md#new-project-from-the-starter-kit) | Laravel application with Capell installed; no Node build or queue worker. |
| Fast local demo               | [Try the demo](install.md#try-the-demo)                                         | Installs the full Foundation, default theme and demo content with explicit flags. |
| Fresh Laravel app             | [Install guide: fresh application](install.md#fresh-laravel-application)        | Best route for a clean production app.                                       |
| Existing Laravel app          | [Install guide: existing application](install.md#existing-laravel-applications) | Preserve users, routes, deploy flow, and existing data.                      |
| Local monorepo development    | [Development](../development/index.md)                                          | Use sibling `capell-4` and `capell-packages-4` repos with path repositories. |
| CI or non-interactive install | `capell:install --no-interaction` with all required flags                       | Pass URL, administrator email, packages and theme explicitly.            |
| Optional package install      | Package README or package docs                                                  | Confirm commands with `php artisan list capell`.                             |
| Upgrade existing app          | [Operations upgrade notes](../operations/upgrading.md)                          | Back up the database and include optional package migrations.                |

## Non-Interactive Flags

For CI, seed jobs, or agent runs, avoid prompts:

```bash
php artisan capell:install \
  --no-interaction \
  --url=https://example.com \
  --packages=all \
  --theme=default \
  --admin-email=admin@example.com
```

This answers every required install decision explicitly. When no account has the administrator email, the install creates one with a generated password and ends with a one-time sign-in link; run `php artisan capell:admin-login-link admin@example.com` for a fresh one. When an account has that email, the install grants it the global administrator role and makes it the default author, without changing its login credentials.

## Related guides

- [Install guide](install.md)
- [Development](../development/index.md)
- [Operations](../operations/index.md)
