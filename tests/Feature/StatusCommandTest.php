<?php

use Headwires\TranslatorClient\TranslatorClientService;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->metadataPath = sys_get_temp_dir().'/translator-client-status-'.uniqid();

    config([
        'translator-client.metadata_path' => $this->metadataPath,
        'translator-client.projects' => [['name' => 'main', 'api_key' => 'lh_proj_abc123000000xyz789', 'path' => lang_path()]],
    ]);
});

afterEach(fn () => File::deleteDirectory($this->metadataPath));

it('shows the last sync of each project', function () {
    app(TranslatorClientService::class)->saveProjectMetadata('lh_proj_abc123000000xyz789', [
        'project' => ['version' => '1.2.3'],
        'locales' => ['en', 'es'],
    ]);

    $this->artisan('translator:status')
        ->expectsOutputToContain('API Key')
        ->expectsOutputToContain('Last Sync')
        ->expectsOutputToContain('1.2.3')
        ->assertExitCode(0);
});

it('says when a project was never synced', function () {
    $this->artisan('translator:status')
        ->expectsOutputToContain('Never synced')
        ->assertExitCode(0);
});

it('says when the API key is missing', function () {
    config(['translator-client.projects' => [['name' => 'main', 'api_key' => null, 'path' => lang_path()]]]);

    $this->artisan('translator:status')
        ->expectsOutputToContain('API key not configured')
        ->assertExitCode(0);
});

it('shows the API and CDN URLs it is configured with', function () {
    config([
        'translator-internal.api_url' => 'https://staging-api.test',
        'translator-internal.api_url_configured' => true,
        'translator-internal.cdn_url' => 'https://staging-cdn.test',
        'translator-internal.cdn_url_configured' => true,
    ]);

    $this->artisan('translator:status')
        ->expectsOutputToContain('LangSyncer API: https://staging-api.test')
        ->expectsOutputToContain('LangSyncer CDN: https://staging-cdn.test')
        ->doesntExpectOutputToContain('production default')
        ->assertExitCode(0);
});

it('warns when the API URL falls back to production', function () {
    config([
        'translator-internal.api_url' => 'https://api.langsyncer.com',
        'translator-internal.api_url_configured' => false,
        'translator-internal.cdn_url_configured' => true,
    ]);

    $this->artisan('translator:status')
        ->expectsOutputToContain('CLI_TRANSLATOR_API_URL is not set in .env, so the production default (https://api.langsyncer.com) is used')
        ->doesntExpectOutputToContain('CLI_TRANSLATOR_CDN_URL is not set')
        ->assertExitCode(0);
});
