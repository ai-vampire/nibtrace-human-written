# Nibtrace – Human-Written Proof of Authorship

A WordPress plugin that records how a post is written in the block editor and shows the
measured facts: how much of the saved text was typed in the editor, how much was pasted, how
much is not in the record, how long the writing took, and whether the record is intact.
Recording is opt-in for each author, and the records stay on the site.

This repository holds the plugin's source, including the TypeScript of its editor script, and
the tools that build and test it. It is updated with every release. License: GPL-2.0-or-later
(`LICENSE`).

## Layout

| Path | Content |
|---|---|
| `plugin/nibtrace-human-written/` | The plugin: PHP classes in `includes/`, one folder per feature, and the editor script's TypeScript in `src/` |
| `tests/php/` | PHPUnit tests, run in wp-env on a single site and on a network |
| `tests/js/` | Vitest unit tests of the editor script |
| `tests/e2e/` | Playwright end-to-end tests in Chromium, Firefox and WebKit, with axe accessibility checks |
| `tests/vectors/` | Test vectors that the PHP and the TypeScript code must both pass |
| `bin/` | Development tools: the class map generator and the release zip builder |

Comments in the code refer to the project's design notes (`PLAN.md`, and decisions such as
W15). Those notes are kept with the project's internal documents and are not part of this
repository.

## Building the editor script

With Node.js 22.22, 24.15, 26 or later, at the repository's root:

```sh
npm ci
npm run build
```

`npm run build` compiles `plugin/nibtrace-human-written/src/editor/index.tsx` with
`@wordpress/scripts` into `plugin/nibtrace-human-written/build/editor.js`.

## Testing

The tests also need Docker, Composer and PHP 8.3.

```sh
composer install
npm run env:start            # WordPress at http://localhost:8888 (wp-env, Docker)
npm run lint                 # ESLint, tsc, PHPCS, class map check, PHPStan
npm run test:js              # Vitest
npm run test:php             # PHPUnit, single site
npm run test:php:multisite   # PHPUnit, network
npm run test:e2e             # Playwright against port 8888
npm run plugin-check         # Plugin Check
```

WordPress 7.0 with PHP 8.1 runs from `.wp-env.wp70.json` on port 8886: pass
`--config=.wp-env.wp70.json` to `wp-env start` and `wp-env run`, and run the end-to-end tests
there with the environment variable `NIBTRACE_E2E_BASE_URL=http://localhost:8886`.

In every wp-env site the plugin folder is the source tree itself (a Docker bind mount). Test
an uninstall with `wp plugin uninstall nibtrace-human-written --skip-delete`; without
`--skip-delete`, or with `wp plugin delete`, WordPress deletes the source files.

## The release zip

```sh
pwsh bin/build-zip.ps1
```

It builds the editor script and writes `dist/nibtrace-human-written-<version>.zip`: the plugin folder
with its built script, without the TypeScript source and the development files.
