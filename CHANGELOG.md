# Changelog

## Unreleased

### Added

- `translator:scan`, `translator:apply` and `translator:sync` print the API or
  CDN URL they connect to, and `translator:status` shows both. They warn when
  `CLI_TRANSLATOR_API_URL` or `CLI_TRANSLATOR_CDN_URL` is not set and the
  production default is in use.
- The README quick start lists `CLI_TRANSLATOR_API_URL`,
  `CLI_TRANSLATOR_API_KEY` and `CLI_TRANSLATOR_CDN_URL` together, and says the
  API URL defaults to production.

### Fixed

- An API key the server does not know (401, or 404 "Project not found") now
  says the key is not valid for the URL the client connected to, instead of
  "Resource not found. Check that the project ID is correct". Error messages
  name `CLI_TRANSLATOR_API_KEY` instead of `TRANSLATOR_API_KEY`.

## 2.0.0

First release as `langsyncer/laravel`. It replaces
`headwires/translator-client` 1.x; see "Upgrading from 1.x" in the README.

### Changed

- Renamed from `headwires/translator-client` to `langsyncer/laravel`. The
  namespace, the config file and the commands are unchanged.
- `translator:scan` needs LangSyncer and a valid API key: the scanner rules run
  on LangSyncer, and the free-plan preview is decided there for every output
  format.
- The `KeyGenerator` class is gone. Keys come from LangSyncer.

### Fixed

- Translations are written to `lang_path()`, the directory Laravel reads.
  `resource_path('lang')` was ignored by every app with a root `lang/`
  directory. If you published the config before, change `path` to
  `lang_path()`.
- Keys stored in dot notation (`points.rules`) are written and served as nested
  arrays again, so `__('home.points')` returns the whole list.
- A sync writes a locale again when a file it wrote was deleted or edited, not
  only when the CDN changed.
- Guzzle 8 is allowed next to Guzzle 7.
- Synced files link to this repository instead of a dead URL, and requests
  identify themselves as `LangSyncerLaravel/2.0`.
