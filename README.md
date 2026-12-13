# LangSyncer for Laravel

Laravel package for [LangSyncer](https://langsyncer.com) - live translation management without deployments.

## Features

- **Live Updates**: Translation changes appear in your app within seconds
- **Static Mode**: Traditional file-based translations for full control
- **Code Scanner**: Find hardcoded strings in your codebase
- **Multi-Project**: Manage multiple translation projects in one app
- **Webhooks**: Auto-sync when translations change in LangSyncer

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12 or 13

## Installation

```bash
composer require langsyncer/laravel
```

Publish the configuration:

```bash
php artisan vendor:publish --tag=translator-client-config
```

## Quick Start

Delivering translations needs a LangSyncer plan with **CDN distribution**.

1. In LangSyncer, click **Manage** on your project and open the **API Key & CDN** tab. Add these three variables to your `.env`, all together:

   ```env
   CLI_TRANSLATOR_API_URL=https://api.langsyncer.com
   CLI_TRANSLATOR_API_KEY=lh_proj_...
   CLI_TRANSLATOR_CDN_URL=https://cdn.langsyncer.com
   ```

   - `CLI_TRANSLATOR_API_URL`: the LangSyncer server the API key belongs to. `translator:scan` and `translator:apply` talk to it. **If it is not set, the package uses production (`https://api.langsyncer.com`)**, so set it explicitly, above all when the key comes from a staging or local LangSyncer.
   - `CLI_TRANSLATOR_API_KEY`: the project's API key, from the **API Key & CDN** tab. It only works on the server it was created on.
   - `CLI_TRANSLATOR_CDN_URL`: where `translator:sync` and live mode download the published translations. Copy the `CLI_TRANSLATOR_CDN_URL=...` line from the same tab; if it is not set, the production CDN (`https://cdn.langsyncer.com`) is used.

   The commands print the URL they connect to, and warn when `CLI_TRANSLATOR_API_URL` or `CLI_TRANSLATOR_CDN_URL` is not set and the production default is in use. `php artisan translator:status` shows both.

   Optionally, choose how translations are loaded (see [Client Modes](#client-modes)):

   ```env
   CLI_TRANSLATOR_CLIENT_MODE=static   # or live
   ```

2. Download the published translations into `lang/`:

   ```bash
   php artisan translator:sync
   ```

3. In the project's **Webhooks** tab, add `https://your-app.com/api/translator/webhook` with the **Translations published** event, so every publish reaches your app within seconds.

Use Laravel's translation helpers as usual:

```php
{{ __('messages.welcome') }}
{{ __('messages.greeting', ['name' => $user->name]) }}
```

## Configuration

### Environment Variables

| Variable | Description | Default |
|----------|-------------|---------|
| `CLI_TRANSLATOR_API_URL` | The LangSyncer API the key belongs to (scan, apply) | `https://api.langsyncer.com` (production) |
| `CLI_TRANSLATOR_API_KEY` | Your project API key from LangSyncer | required |
| `CLI_TRANSLATOR_CDN_URL` | Where published translations are downloaded from | `https://cdn.langsyncer.com` (production) |
| `CLI_TRANSLATOR_CLIENT_MODE` | `static`, `live`, or `auto` | `static` |
| `CLI_TRANSLATOR_SYNC_STRATEGY` | `overwrite` or `merge` | `overwrite` |
| `CLI_TRANSLATOR_CLIENT_CACHE_TTL` | Cache TTL in seconds (live mode) | `3600` |
| `CLI_TRANSLATOR_CLIENT_WEBHOOK_ENABLED` | Enable webhook endpoint | `true` |

### Client Modes

#### Static Mode (Default)

Translations written as PHP files in your app's `lang/` directory (`lang_path()`), one per group. The publish webhook rewrites them.

```env
CLI_TRANSLATOR_CLIENT_MODE=static
```

#### Live Mode

Translations loaded from cache, updated instantly via webhooks. Uses your project's configured cache driver.

```env
CLI_TRANSLATOR_CLIENT_MODE=live
```

#### Auto Mode

Automatically selects live mode for serverless (Vapor) or static mode otherwise.

```env
CLI_TRANSLATOR_CLIENT_MODE=auto
```

### Sync Strategies

#### Overwrite (Default)

Replaces local files completely. Use when LangSyncer is your source of truth.

```env
CLI_TRANSLATOR_SYNC_STRATEGY=overwrite
```

#### Merge

Preserves local-only keys while updating from LangSyncer. CDN values take precedence for existing keys.

```env
CLI_TRANSLATOR_SYNC_STRATEGY=merge
```

## Commands

### translator:sync

Download translations from LangSyncer:

```bash
php artisan translator:sync

# Sync specific project (if using multi-project)
php artisan translator:sync --project=main

# Force sync (ignore checksums)
php artisan translator:sync --force
```

### translator:warmup

Pre-cache translations for live mode. Run during deployment:

```bash
php artisan translator:warmup
```

### translator:status

Check configuration and connection status:

```bash
php artisan translator:status
```

Output:
```
LangSyncer API: https://api.langsyncer.com
LangSyncer CDN: https://cdn.langsyncer.com

Project Name
   API Key: 019bd1c2-... (configured)
   Path: /var/www/app/resources/lang
   Mode: live
   Cache TTL: 3600s
   Webhook: configured
```

### translator:scan

Scan your codebase for hardcoded strings:

```bash
php artisan translator:scan
```

Scans `.blade.php` and `.php` files for text that should be translated.
The scan needs a connection to LangSyncer and a valid API key: LangSyncer
decides which strings are worth translating and their keys. On a plan
without the Code Scanner it shows a preview of three results.

### translator:apply

Apply approved scanner suggestions and activate translations:

```bash
php artisan translator:apply
```

## Scanner Architecture

### Server-Side Intelligence (v2)

The client extracts raw string candidates from your codebase and sends
them to LangSyncer, which decides which ones are worth translating and
gives each one its key, placeholders and confidence score.

### How It Works

1. `translator:scan` extracts raw text candidates: the string, file path,
   line, element type and a short piece of the surrounding source (about
   100 characters for Blade, the line for PHP). Whole files are never sent.
   Strings without letters and, in PHP, single tokens without spaces
   (identifiers, keys, class names, paths) are left out on your machine.
2. Candidates are sent to `POST /api/scanner/process-raw` in batches of 250.
   A batch the server rate limits or fails on is retried.
3. The server returns the candidates it kept, with their keys, and the
   ones it skipped. On a plan without the Code Scanner it returns a preview
   of three.
4. `translator:scan` stores the results for review in LangSyncer
   (`analyze-and-store`, or `analyze-ai` with `--ai`).

### API Endpoint: `POST /api/scanner/process-raw`

**Request:**

```json
{
  "project_id": "your-api-key",
  "candidates": [
    {
      "text": "Save Changes",
      "file": "resources/views/posts/edit.blade.php",
      "line": 15,
      "element_type": "button",
      "file_type": "blade"
    }
  ]
}
```

**Response:**

```json
{
  "has_scanner_access": true,
  "preview_limit": null,
  "processed": [
    {
      "text": "Save Changes",
      "key": "posts-edit.buttons.save",
      "value": "Save Changes",
      "confidence": 85,
      "params": [],
      "file": "resources/views/posts/edit.blade.php",
      "line": 15
    }
  ],
  "skipped": [],
  "stats": {
    "total": 1,
    "processed": 1,
    "skipped": 0,
    "high_confidence": 1,
    "medium_confidence": 0,
    "low_confidence": 0
  }
}
```

### Upgrading from 1.x

- The package was renamed from `headwires/translator-client` to
  `langsyncer/laravel`. Replace it in `composer.json`; the namespace, the
  config file and the commands are unchanged.
- `translator:scan` no longer works offline: it needs LangSyncer and a
  valid API key, and fails when it cannot reach them.
- The `KeyGenerator` class has been removed. Keys come from LangSyncer.
- The free-plan preview is decided by LangSyncer and applies to every
  output format (`--format=json`, `--format=csv`, `--output`).

## Multi-Project Setup

Configure multiple projects in `config/translator-client.php`:

```php
'projects' => [
    [
        'name' => 'main',
        'api_key' => env('CLI_TRANSLATOR_API_KEY'),
        'path' => lang_path(),
        'scan_paths' => ['resources/views', 'app'],
    ],
    [
        'name' => 'package',
        'api_key' => env('CLI_TRANSLATOR_PACKAGE_API_KEY'),
        'path' => base_path('vendor/your-package/resources/lang'),
        'scan_paths' => ['vendor/your-package/resources/views'],
    ],
],
```

Sync specific project:

```bash
php artisan translator:sync --project=package
```

## Webhooks

The package automatically registers a webhook endpoint at `/api/translator/webhook`. Add your app's URL with that path in the project's **Webhooks** tab in LangSyncer. It must be reachable from the internet over HTTPS.

When you publish, LangSyncer calls it: static mode runs `translator:sync`, live mode clears the translation cache. Calls are signed with a secret carried inside your API key, so there is nothing else to configure.

Customize the route:

```env
CLI_TRANSLATOR_CLIENT_WEBHOOK_ROUTE=/custom/webhook/path
```

Disable webhooks:

```env
CLI_TRANSLATOR_CLIENT_WEBHOOK_ENABLED=false
```

## Deployment

Add to your deployment script:

```bash
php artisan translator:sync
php artisan translator:warmup  # if using live mode
```

### Laravel Scheduler

Auto-sync translations:

```php
// app/Console/Kernel.php
protected function schedule(Schedule $schedule)
{
    $schedule->command('translator:sync')
        ->hourly()
        ->withoutOverlapping();
}
```

## File Structure

After syncing (static mode):

```
lang/
├── en/
│   ├── messages.php      # Managed by LangSyncer
│   ├── auth.php          # Managed by LangSyncer
│   └── custom.php        # Your local translations (safe)
└── es/
    ├── messages.php
    ├── auth.php
    └── custom.php
```

> **Note**: Synced files include a warning header, and a sync writes them again if they are edited or deleted. Create separate files for local-only translations, or use the `merge` strategy.

Full guide: [Getting Started with LangSyncer for Laravel](https://langsyncer.com/documentation/getting-started).

## License

MIT

## Support

- Documentation: [langsyncer.com/documentation](https://langsyncer.com/documentation)
- Issues: [GitHub Issues](https://github.com/nicolaeum/langsyncer-laravel/issues)
