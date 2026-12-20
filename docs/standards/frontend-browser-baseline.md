# Frontend browser baseline

Capell's public pages run scripts that visitors cannot opt out of: the consent runtime, the page-view and click counter, the widget runtime and the agent bridge. If a browser cannot parse one of them, the whole script stops with a `SyntaxError`. If it reaches a built-in the browser lacks, it stops with a `TypeError`. Either way the feature fails silently for that visitor: consent choices are not read, nothing is counted, and widgets do not open.

So every public runtime must parse and run on **Safari 16 and iOS Safari 16** (2022), and on Chrome and Edge 110 and Firefox 115 (2023) or later. Those are the first versions with the Array copy methods (`toSorted()`, `toReversed()` and `toSpliced()`) that Alpine 3.16.2 and later use.

## What this means when you write a runtime

There are three ways a script reaches the browser, and they are protected differently:

| How it ships                                                                                                                                  | Syntax                                                                       | Built-ins and regular expressions |
| --------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- | --------------------------------- |
| Bundled by Vite into `publishes/build` (`capell-frontend.js`, `widget-runtime.js`, `agent-bridge.js`, `stylesheet-recovery.js`)               | Lowered to Safari 16 by `build.target` in `packages/frontend/vite.config.js` | Shipped as written                |
| Read by PHP and inlined into the page as written: sources (`activity-beacon.js`, `privacy-runtime.js`) and the built `stylesheet-recovery.js` | A source is shipped as written; the built file was lowered by Vite first     | Shipped as written                |
| Written inline in a Blade view (the language suggestion banner)                                                                               | Shipped as written                                                           | Shipped as written                |

Vite never adds missing built-ins and never rewrites regular expressions, so no runtime may use:

- `Array.fromAsync()`, `Object.groupBy()`, `Map.groupBy()` or `Promise.withResolvers()`;
- the Set methods `union()`, `intersection()`, `difference()`, `symmetricDifference()`, `isSubsetOf()`, `isSupersetOf()` and `isDisjointFrom()`;
- regex lookbehind, `(?<=…)` or `(?<!…)`: match the preceding character with `(?:^|[^…])` instead;
- the regex `v` flag.

These are flagged wherever they are called: directly, through `?.`, by a computed name such as `list['at']`, or on `window`, `globalThis` or `self`, as in `window.structuredClone(value)`. A `RegExp(...)` pattern or flags written as a string or a template literal is read too. Feature detection that does not call the method, such as `if (Array.prototype.at)`, is not flagged.

Every script must also parse as ES2021. Safari 16.0 supports most of ES2022 but not class static blocks, which arrived in 16.4, and the guard cannot refuse those alone, so it holds scripts to ES2021: no class fields or private members (`#name`), `#name in object`, top-level `await` or class static blocks.

This holds for sources Vite bundles too, even though Vite would lower that syntax. PHP can read any file in the package and inline it as written, so no script may depend on being bundled.

## How it is enforced

`packages/frontend/tests/JavaScript/browser-baseline.test.mjs` parses scripts with acorn rather than matching text, so comments and strings never trip it and other spellings of a call are not missed. It checks that:

- every `.js`, `.mjs` and `.cjs` file in the package, outside the `tests`, `node_modules` and `vendor` directories at its root, parses at ES2021 as a module or as a classic script. That covers every source under `resources/js`, including any directory deeper in named `vendor`, and every bundle under `publishes/build`. Every executable inline `<script>` in `resources/views` parses at ES2021 as its `type` attribute says;
- none of those scripts calls a built-in or uses a regular expression feature listed above, including the libraries the bundles import;
- the build config that `vite.config.js` produces still targets `safari16`, `ios16`, `chrome110`, `edge110` and `firefox115`, for both `build.target` and `build.cssTarget`.

Two files are exempt by name, because only Node runs them: `vite.config.js` and `resources/js/capell-vite-inputs.js`, which an application's Vite config imports. They may use anything Node supports, such as top-level `await`. The guard fails if either file is renamed or removed, so the exemption cannot outlive it. Never add a file a browser loads to that list.

The guard does not look for which scripts PHP inlines. Every script is held to the baseline, so a file is covered whether or not anything names it, and however PHP builds its path.

It runs with the other frontend runtime tests:

```bash
cd packages/frontend
node --experimental-vm-modules --test tests/JavaScript/*.test.mjs
```

A new runtime is covered as soon as it is added to the package or written inline in a view. An inline Blade script must hold plain JavaScript, with no Blade echoes, so that it can be parsed; pass data to it through `data-` attributes instead. If you need a feature on the list, raise the baseline deliberately: change this page, the build target and the test together.
