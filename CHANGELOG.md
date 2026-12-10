# Changelog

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
