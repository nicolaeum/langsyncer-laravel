<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Projects
    |--------------------------------------------------------------------------
    |
    | Define the projects to sync translations from. Each project has:
    | - name: A unique identifier for the project (used with --project option)
    | - api_key: The project's API key from Headwires Translator
    | - path: Where to store translation files (absolute path)
    | - scan_paths: Paths to scan for hardcoded strings (used by translator:scan)
    |
    | For main app translations, use lang_path(): the directory Laravel reads,
    | lang/ or resources/lang depending on the app.
    | For package translations, use the vendor path, e.g.:
    | base_path('vendor/your-package/resources/lang')
    |
    | Locales are automatically fetched from each project's manifest.
    |
    */
    'projects' => [
        [
            'name' => env('CLI_TRANSLATOR_PROJECT_NAME', 'main'),
            'api_key' => env('CLI_TRANSLATOR_API_KEY'),
            'path' => lang_path(),
            'scan_paths' => [
                'resources/views',
                'app',
            ],
        ],
        // Example: Package translations
        // [
        //     'name' => 'boilerplate',
        //     'api_key' => env('CLI_TRANSLATOR_PACKAGE_API_KEY'),
        //     'path' => base_path('vendor/your-package/resources/lang'),
        //     'scan_paths' => [
        //         'vendor/your-package/resources/views',
        //         'vendor/your-package/src',
        //     ],
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Mode
    |--------------------------------------------------------------------------
    |
    | Determines how translations are loaded:
    | - 'static': File-based, requires sync command or webhook
    | - 'live': Cache-based with instant updates via webhooks
    | - 'auto': Detects best mode (live for Vapor/serverless, static otherwise)
    |
    */
    'mode' => env('CLI_TRANSLATOR_CLIENT_MODE', 'static'),

    /*
    |--------------------------------------------------------------------------
    | Sync Strategy
    |--------------------------------------------------------------------------
    |
    | Determines how translations are handled during sync:
    | - 'overwrite': Replaces local files completely with CDN version (default)
    | - 'merge': Merges CDN translations with local, preserving local-only keys
    |            CDN values take precedence for existing keys (recursive merge)
    |
    */
    'sync_strategy' => env('CLI_TRANSLATOR_SYNC_STRATEGY', 'overwrite'),

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | Used for live mode and caching manifests.
    |
    | By default, the package uses Laravel's default cache store (CACHE_STORE).
    | Only set CLI_TRANSLATOR_CLIENT_CACHE_DRIVER if you want translations
    | cached in a different store than the rest of your application.
    |
    */
    'cache' => [
        'driver' => env('CLI_TRANSLATOR_CLIENT_CACHE_DRIVER'),
        'prefix' => env('CLI_TRANSLATOR_CLIENT_CACHE_PREFIX', 'translator'),
        'ttl' => (int) env('CLI_TRANSLATOR_CLIENT_CACHE_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadata Path
    |--------------------------------------------------------------------------
    |
    | Path for storing sync metadata (checksums, timestamps).
    | Only used in static mode.
    |
    */
    'metadata_path' => env('CLI_TRANSLATOR_METADATA_PATH', storage_path('translator-client')),

    /*
    |--------------------------------------------------------------------------
    | Webhook Configuration
    |--------------------------------------------------------------------------
    |
    | Webhook endpoint for receiving translation update notifications.
    | Each project in Headwires Translator should have a webhook configured
    | pointing to this endpoint. The webhook payload includes the api_key
    | to identify which project was updated.
    |
    */
    'webhook' => [
        'enabled' => (bool) env('CLI_TRANSLATOR_CLIENT_WEBHOOK_ENABLED', true),
        'route' => env('CLI_TRANSLATOR_CLIENT_WEBHOOK_ROUTE', '/api/translator/webhook'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scanner Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the translator:scan command that finds hardcoded
    | strings in your codebase.
    |
    */
    'scanner' => [
        // Directories to exclude from scanning
        'excluded_directories' => [
            'vendor',
            'node_modules',
            'storage',
            'bootstrap/cache',
        ],
    ],
];
