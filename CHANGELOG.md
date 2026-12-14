# Changelog

## Unreleased

### Changed

- PHP files (and the class of single-file components) are read with the PHP
  tokenizer, so each string is judged by the call, argument or array key it
  belongs to:
  - text slots are sent, one-word labels included: `->label()`,
    `->title()`, `->helperText()`, mail and notification lines, flash
    messages, toasts, `addError()`, `abort()`, `'title' => '...'`,
    `text: '...'`, Livewire's `#[Title]` and validation messages;
  - Artisan commands, log and debug calls, internal exceptions, enum case
    values, casts, keys and the arguments of calls that take names (config,
    routes, queries, views, events, date formats) are left out; in services
    and jobs only text slots are sent.
- Visible text is sent as whole sentences: across lines, inline elements
  (`<strong>`, `<a>`, `<code>`, `<br>`...) and echoes, with the inline HTML
  kept and whitespace collapsed. Apply writes such text as
  `{!! __('key', [...]) !!}` with every echo escaped through `e()`, so the
  page renders the same.
- A concatenation is sent once and whole, its expressions as placeholders
  (`$user->name."'s Team"` is `{$user->name}'s Team`), never a piece of it.
- Arrays and `match` blocks keyed by locale, AI prompts and messages, and
  sample or fake data files are not sent; nor is the brand from
  `composer.json`/`package.json` or what logo components hold.
- Text around echoes is sent whole (`Convert {{ $from }} to {{ $to }}`),
  so LangSyncer can turn the echoes into placeholders.
- Candidates are sent with paths relative to the app instead of absolute.

### Fixed

- `translator:apply` rewrites each text for where it sits and never writes
  invalid code: `{{ __() }}` for text and attribute values, `__()` in PHP,
  `{{ Js::from(__()) }}` in Alpine and event handlers, with placeholders
  filled from the original text. What it cannot rewrite safely (PHP
  attributes such as `#[Title]`, constants, defaults) is left as it is and
  reported, and only the reviews that were rewritten are marked as applied.
- Code samples (`<pre>`, `<code>`, `<kbd>`, `<samp>`), `@push`/`@section`
  blocks of styles or scripts, event handler attributes, quotes in prose,
  Scribe's generated API docs and the app's own name are no longer sent as
  text.

## 2.1.0

### Added

- `translator:scan`, `translator:apply` and `translator:sync` print the API or
  CDN URL they connect to, and `translator:status` shows both. They warn when
  `CLI_TRANSLATOR_API_URL` or `CLI_TRANSLATOR_CDN_URL` is not set and the
  production default is in use.
- The README quick start lists `CLI_TRANSLATOR_API_URL`,
  `CLI_TRANSLATOR_API_KEY` and `CLI_TRANSLATOR_CDN_URL` together, and says the
  API URL defaults to production.

### Fixed

- `translator:scan` no longer sends template code as text, which was most of
  what it found in a Livewire 4 app:
  - single-file components (`⚡name.blade.php`) are scanned as a PHP class
    plus a Blade template, and `#[Title('...')]` is found as a page title;
  - multi-line comments, `<?php ?>`, `@php`, `<script>`, `<style>` and
    Alpine or bound attribute values are skipped;
  - values of attributes that are never text (`class`, `id`, `href`,
    `wire:*`, `data-*`, `variant`...) are skipped;
  - strings inside `{{ }}` and directive arguments follow the PHP rules, and
    strings already passed to `__()`, `trans()` or `@lang` are skipped;
  - array keys with `*`, regular expressions and SQL fragments are skipped.
- A one-line `@php(...)` no longer hides the rest of the file from the scan.
- `email@example.com` is no longer mistaken for an `@example` directive.
- `in_attribute` is set for attribute values, so `placeholder`, `title` and
  `alt` are recognised.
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
