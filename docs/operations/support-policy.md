# Capell support policy

**Only the newest Capell version gets fixes, including security fixes.** An older version gets none, and no version has a fixed term of support. When a fix comes out, update to the version that carries it.

This page is the one place that says how long Capell is supported. It covers Core, Admin, Frontend, Marketplace and the `capell-app/capell` package that installs them together. The current public line is **1.x**. For PHP, databases, browsers and hosts, see [What Capell supports](compatibility.md#what-capell-supports).

## What this means for you

- Update when a new version comes out. [Upgrading Capell](upgrading.md) shows how, and the [changelog](https://github.com/capell-app/capell/blob/main/CHANGELOG.md) says what changed.
- Keep all Capell packages on the same version. If you find a fault, update them together first, then check whether it is still there.
- A fix has shipped when it stands under a version number in the changelog. An `Unreleased` entry has not.
- No Capell version is a long-term support (LTS) version.
- Report a vulnerability as the [security policy](../../SECURITY.md#reporting-a-vulnerability) says. It also gives the times we aim for.

## Optional packages

An optional package has a version number of its own. Here too, only the newest version of the package gets fixes. Read its Composer constraints on Core to see which Capell versions it runs with, and its release notes where they exist.

## One public version line

The [changelog](https://github.com/capell-app/capell/blob/main/CHANGELOG.md#v100---2026-07-11) identifies 1.x as the public line after the re-baseline. The five split-package Composer manifests alias `dev-main` to `1.x-dev`, and the [aggregate manifest](../../composer.json) uses the same alias. A development alias is a Composer compatibility label, not a tagged stable release.

Historical `v2.0.x` tags may remain in local clones. They do not establish a current 2.x support promise. The [next-major compatibility decision](../packages/core-next-major-compatibility-decision.json) is planning evidence; it is not a release announcement.

This page does not name a latest published version. Local repository refs do not show what Packagist has indexed.

The extension API version is separate from the Foundation release version. A package's `capellApiVersion` constraint must match the extension API it has tested; matching the constraint alone does not prove behavioural compatibility.

## Roadmap

The [public roadmap](https://capell.app/roadmap) lists what Capell plans to build next. It is the place to look for upcoming work. A roadmap item is not a release date unless the roadmap gives one. A feature that has shipped is recorded in the changelog and release notes, not by the roadmap alone.

## PHP, Laravel and Filament compatibility

The aggregate [Composer manifest](../../composer.json) currently requires PHP `^8.4`, Laravel `^13.0` and Filament `^5.12.1`. The [installation requirements](../getting-started/install.md#requirements) describe the required runtime and extensions. The [Core support policy](../../packages/core/README.md#requirements-and-support-policy) covers the declared dependency ranges and says that an upstream dependency reaching end of life may require a dependency upgrade to receive a safe fix. These constraints do not promise adoption of an upstream release on a particular date.

## Upgrade and deprecation promise

The [extension API policy](../packages/extension-api-versioning.md#deprecation-and-removal) establishes the stable-surface commitment:

- Deprecate a stable API first, name its replacement and list it in a minor release's notes. It keeps working unchanged.
- Retain it for at least one minor release; do not remove it in the release that deprecates it.
- Remove it only in the next major release, with migration guidance in that release's notes.
- Do not introduce a behavioural or signature break to a stable surface within a major line when it cannot follow that process. Experimental and internal surfaces are outside this commitment.

Capell has not committed to a calendar notice period beyond the one-minor-release minimum.

Before changing production, back up the database, media and application configuration, review the target release notes and test the upgrade in a staging application. Follow [Upgrading Capell](upgrading.md) for package updates, migration planning, durable upgrade records, cache refresh and post-upgrade checks. Run the upgrade dry run before applying changes and test optional packages against the target release.

The upgrade tooling records work and reports compatibility findings. It does not establish that a backup exists or that every migration is reversible. Follow [Backups and restore](backups.md) for disaster recovery; Page history and upgrade-step rollback have narrower scopes.

## Related guides

- [Upgrading Capell](upgrading.md)
- [Public roadmap](https://capell.app/roadmap)
- [Extension API versioning](../packages/extension-api-versioning.md)
- [What Capell supports](compatibility.md#what-capell-supports)
- [Security reporting](../../SECURITY.md#reporting-a-vulnerability)
