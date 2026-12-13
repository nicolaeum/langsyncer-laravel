<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/translator-client-command-'.uniqid();

    config([
        'translator-internal.cdn_url' => 'https://cdn.test',
        'translator-client.metadata_path' => "{$this->root}/meta",
        'translator-client.projects' => [['name' => 'main', 'api_key' => 'key', 'path' => "{$this->root}/lang"]],
    ]);

    Http::fake([
        'https://cdn.test/key/manifest.json' => Http::response([
            'project' => ['version' => '1.0.0'],
            'locales' => ['en', 'es'],
            'files' => [
                'en' => ['checksum' => 'md5:en', 'size' => 10],
                'es' => ['checksum' => 'md5:es', 'size' => 10],
            ],
        ]),
        'https://cdn.test/key/en.json' => Http::response(['project' => ['home' => ['title' => 'Welcome']]]),
        'https://cdn.test/key/es.json' => Http::response(['project' => ['home' => ['title' => 'Bienvenido']]]),
    ]);
});

afterEach(fn () => File::deleteDirectory($this->root));

it('downloads every locale into lang files', function () {
    $this->artisan('translator:sync')
        ->expectsOutputToContain('en: Downloaded 1 keys')
        ->expectsOutputToContain('es: Downloaded 1 keys')
        ->expectsOutput('Sync completed successfully!')
        ->assertExitCode(0);

    expect((require "{$this->root}/lang/es/home.php")['title'])->toBe('Bienvenido');
});

it('skips locales that have not changed, unless forced', function () {
    $this->artisan('translator:sync')->assertExitCode(0);

    $this->artisan('translator:sync')->expectsOutputToContain('en: Up to date')->assertExitCode(0);
    $this->artisan('translator:sync --force')->expectsOutputToContain('en: Downloaded 1 keys')->assertExitCode(0);
});

it('syncs only the project asked for', function () {
    $this->artisan('translator:sync --project=other')
        ->expectsOutputToContain("Project with api_key 'other' not found")
        ->assertExitCode(1);
});

it('marks synced files as generated', function () {
    $this->artisan('translator:sync')->assertExitCode(0);

    expect(File::get("{$this->root}/lang/en/home.php"))
        ->toContain('AUTO-GENERATED FILE - DO NOT EDIT MANUALLY')
        ->toContain('https://github.com/nicolaeum/langsyncer-laravel');
});

it('fails when no project is configured', function () {
    config(['translator-client.projects' => []]);

    $this->artisan('translator:sync')->assertExitCode(1);
});

it('says which CDN it downloads from, and warns when it is the production default', function () {
    config(['translator-internal.cdn_url_configured' => false]);

    $this->artisan('translator:sync')
        ->expectsOutputToContain('Connecting to https://cdn.test')
        ->expectsOutputToContain('CLI_TRANSLATOR_CDN_URL is not set in .env')
        ->assertExitCode(0);
});
