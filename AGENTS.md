# Capell Foundation Monorepo

Owns the stable Core, Admin, Frontend, Installer and Marketplace contracts. Commerce, marketing and operations belong in the App; optional features in companion Packages.

- Read the affected `packages/*/AGENTS.md` first. Core never imports optional packages, UI siblings or provider runtimes.
- Public output, caches, fragments and exports carry no authoring state or internals. Blade receives hydrated render data and never queries or lazy-loads.
- Use manifest provider buckets and typed registries; keep stable API baselines. Never bypass extension contracts or edit vendor code.
- Use this checkout's `./capell`. Worktrees are based on `origin/main` under the shared `.capell-wt` root and provisioned before their first gate. Never run `git remote` or `git config` in a worktree.
- Stage explicit paths; run `git show --stat HEAD` before every push.
- Every column a list, filter, link or clean-up looks rows up by has an index, in small tables too, and so has the column a list is sorted by when it opens. Builder and reviewer run `EXPLAIN` on each new or changed query; `EveryAdminListTest` and `QueryPlans` check it.
- Line coverage stays at or above 90%. Never weaken, skip or delete tests to get green.
- Screenshot acceptance needs shared-runner provenance; ad-hoc captures are diagnostic only.
- This repository is public: ticket and ledger IDs (`CAP-1234`) never appear in source, commit messages, PR titles or PR bodies.
- Merge by adding `ready-to-merge`; the merge queue merges it. Held PRs carry `awaiting-merge` instead.

Procedures: `.agents/docs/` — file names describe the operation; read only the one you need.
