# Frontend browser baseline

Capell's public pages run scripts that visitors cannot opt out of: the consent runtime, the page-view and click counter, the widget runtime and the agent bridge. If a browser cannot parse one of them, the whole script stops with a `SyntaxError`. If it reaches a built-in the browser lacks, it stops with a `TypeError`. Either way the feature fails silently for that visitor: consent choices are not read, nothing is counted, and widgets do not open.

So every public runtime must parse and run on **Safari 14 and iOS Safari 14**, and on every later version of the evergreen browsers (Chrome, Edge and Firefox from 2020 onwards).

## What this means when you write a runtime

There are three ways a script reaches the browser, and they are protected differently:

| How it ships                                                                                                                                  | Syntax                                                                       | Built-ins and regular expressions |
| --------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- | --------------------------------- |
| Bundled by Vite into `publishes/build` (`capell-frontend.js`, `widget-runtime.js`, `agent-bridge.js`, `stylesheet-recovery.js`)               | Lowered to Safari 14 by `build.target` in `packages/frontend/vite.config.js` | Shipped as written                |
| Read by PHP and inlined into the page as written: sources (`activity-beacon.js`, `privacy-runtime.js`) and the built `stylesheet-recovery.js` | A source is shipped as written; the built file was lowered by Vite first     | Shipped as written                |
| Written inline in a Blade view (the language suggestion banner)                                                                               | Shipped as written                                                           | Shipped as written                |

Vite never adds missing built-ins and never rewrites regular expressions, so no runtime may use:

- `Array.prototype.at()` or `String.prototype.at()`: use `list[list.length - 1]`;
- `Object.hasOwn()`: use `Object.prototype.hasOwnProperty.call(object, key)`;
- `crypto.randomUUID()` called directly: use `crypto.randomUUID?.()` with a fallback, as the widget runtime does;
- `findLast()`, `findLastIndex()`, `structuredClone()`, `toSorted()`, `toReversed()`, `toSpliced()`, `Array.fromAsync()`, `Object.groupBy()`, `Map.groupBy()` or `Promise.withResolvers()`;
- the Set methods `union()`, `intersection()`, `difference()`, `symmetricDifference()`, `isSubsetOf()`, `isSupersetOf()` and `isDisjointFrom()`;
- regex lookbehind, `(?<=…)` or `(?<!…)`: match the preceding character with `(?:^|[^…])` instead;
- the regex `d` and `v` flags.

These are flagged wherever they are called: directly, through `?.`, by a computed name such as `list['at']`, or on `window`, `globalThis` or `self`, as in `window.structuredClone(value)`. A `RegExp(...)` pattern or flags written as a string or a template literal is read too. Feature detection that does not call the method, such as `if (Array.prototype.at)`, is not flagged.

Avoid `Array.prototype.with()` (Safari 16) as well. The guard does not flag it, because `.with(` is a common method name in the libraries the bundles import, so copy the array and assign the index instead.

A script shipped as written must also parse as ES2021, which Safari 14 supports in full. That rules out class fields and private members (`#name`), `#name in object`, top-level `await` and class static blocks. Safari 14.0 does accept public instance fields, but the guard refuses them along with the rest of ES2022.

## How it is enforced

`packages/frontend/tests/JavaScript/browser-baseline.test.mjs` parses scripts with acorn rather than matching text, so comments and strings never trip it and other spellings of a call are not missed. It checks that:

- every script shipped as written parses at ES2021. That covers every bundle under `publishes/build`, every executable inline `<script>` in `resources/views`, and every file under `resources/js` or `publishes/build` that a string in the package's PHP names (`src`, `routes`, `config` and Blade views; everything but `tests`), however the path is built (`dirname(__DIR__, n) . '/…'`, `__DIR__ . "/../../…"`, a constant or a bare `'/x.js'`). Discovery fails closed: a named file is treated as inlined unless the test lists it as named only, with the reason (a Vite input whose built bundle is scanned, or the Node-side `capell-vite-inputs.js`). The test fails when a listed file is no longer named by any PHP, when PHP reads a listed file, and when PHP reads a `.js` path the scan cannot resolve;
- no source under `resources/js`, no built bundle (including the libraries it imports) and no inline Blade script calls a built-in or uses a regular expression feature listed above;
- the build config that `vite.config.js` produces still targets `safari14` and `ios14`, for both `build.target` and `build.cssTarget`.

The scan reads PHP as text, so it has known limits. Keep runtime paths in a plain single- or double-quoted string, and call the read on that string, or on a variable, constant or method that holds it. The scan cannot see:

- a path written in a heredoc or nowdoc;
- a file name built entirely at run time, such as from a variable or config value, with no `.js` string in the PHP;
- a read that reaches the path through more than one variable, constant or method.

It runs with the other frontend runtime tests:

```bash
cd packages/frontend
node --experimental-vm-modules --test tests/JavaScript/*.test.mjs
```

A new runtime is covered as soon as it is added under `resources/js`, wired in by PHP or written inline in a view. An inline Blade script must hold plain JavaScript, with no Blade echoes, so that it can be parsed; pass data to it through `data-` attributes instead. If you need a feature on the list, raise the baseline deliberately: change this page, the build target and the test together.
