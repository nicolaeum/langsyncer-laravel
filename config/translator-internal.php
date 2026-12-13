<?php

/**
 * Internal configuration for the Translator Client package.
 *
 * This file contains service-level settings that should NOT be modified
 * by end users. These values are set by the package maintainers.
 *
 * For development/testing, you can override these via .env variables.
 */

return [
    /*
    |--------------------------------------------------------------------------
    | LangSyncer API URL
    |--------------------------------------------------------------------------
    |
    | The base URL for the LangSyncer API. This is used by the
    | scanner to send candidates for analysis and storage.
    |
    | Set CLI_TRANSLATOR_API_URL in .env. Without it the production server
    | is used, and the commands that talk to the API warn about it.
    |
    */
    'api_url' => env('CLI_TRANSLATOR_API_URL', 'https://api.langsyncer.com'),

    'api_url_configured' => filled(env('CLI_TRANSLATOR_API_URL')),

    /*
    |--------------------------------------------------------------------------
    | CDN URL
    |--------------------------------------------------------------------------
    |
    | The base URL for the CDN where translation files are hosted.
    |
    | Set CLI_TRANSLATOR_CDN_URL in .env. Without it the production CDN is
    | used, and the commands that download from it warn about it.
    |
    */
    'cdn_url' => env('CLI_TRANSLATOR_CDN_URL', 'https://cdn.langsyncer.com'),

    'cdn_url_configured' => filled(env('CLI_TRANSLATOR_CDN_URL')),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeout
    |--------------------------------------------------------------------------
    |
    | Timeout in seconds for HTTP requests to CDN.
    |
    */
    'http_timeout' => 30,

    /*
    |--------------------------------------------------------------------------
    | Scanner Settings
    |--------------------------------------------------------------------------
    |
    | Technical settings for the scanner API communication.
    |
    */
    'scanner' => [
        'api_timeout' => 300,
        'chunk_size' => 250,
    ],
];
