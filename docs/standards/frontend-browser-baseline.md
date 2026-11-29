# Frontend browser baseline

Capell's public pages run scripts that visitors cannot opt out of: the consent runtime, the page-view and click counter, the widget runtime and the agent bridge. If a browser cannot parse one of them, the whole script stops with a `SyntaxError`. If it reaches a built-in the browser lacks, it stops with a `TypeError`. Either way the feature fails silently for that visitor: consent choices are not read, nothing is counted, and widgets do not open.

So every public runtime must parse and run on **Safari 14 and iOS Safari 14**, and on every later version of the evergreen browsers (Chrome, Edge and Firefox from 2020 onwards).

## What this means when you write a runtime

There are two ways a runtime reaches the browser, and they are protected differently:

| How it ships                                                                                          | Syntax                                                                       | Built-ins and regular expressions |
| ----------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- | --------------------------------- |
| Bundled by Vite into `publishes/build` (`capell-frontend.js`, `widget-runtime.js`, `agent-bridge.js`) | Lowered to Safari 14 by `build.target` in `packages/frontend/vite.config.js` | Shipped as written                |
| Read by PHP and inlined into the page as written (`activity-beacon.js`, `privacy-runtime.js`)         | Shipped as written                                                           | Shipped as written                |

Vite never adds missing built-ins and never rewrites regular expressions, so no runtime may use:

- `Array.prototype.at()` or `String.prototype.at()`: use `list[list.length - 1]`;
- `Object.hasOwn()`: use `Object.prototype.hasOwnProperty.call(object, key)`;
- `crypto.randomUUID()` called directly: use `crypto.randomUUID?.()` with a fallback, as the widget runtime does;
- `findLast()`, `findLastIndex()`, `structuredClone()`, `toSorted()`, `toReversed()`, `toSpliced()`, `Object.groupBy()` or `Promise.withResolvers()`;
- regex lookbehind, `(?<=…)` or `(?<!…)`: match the preceding character with `(?:^|[^…])` instead.

A script inlined as written must also avoid syntax newer than Safari 14, such as class static blocks.

## How it is enforced

`packages/frontend/tests/JavaScript/browser-baseline.test.mjs` scans:

- every source under `packages/frontend/resources/js`, and every bundle under `publishes/build`, which includes the libraries they import, for the built-ins and regular expression syntax above;
- every script that PHP under `packages/frontend/src` reads from `resources/js`, for newer syntax;
- `vite.config.js`, to confirm the build target still includes `safari14` and `ios14`.

It runs with the other frontend runtime tests:

```bash
cd packages/frontend
node --experimental-vm-modules --test tests/JavaScript/*.test.mjs
```

A new runtime is covered as soon as it is added under `resources/js` or wired in by PHP. If you need a feature on the list, raise the baseline deliberately: change this page, the build target and the test together.
