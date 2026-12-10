<?php

use Headwires\TranslatorClient\TranslatorClientService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->service = new TranslatorClientService();
    $this->metadataPath = sys_get_temp_dir().'/translator-client-test-'.uniqid();

    config([
        'translator-internal.cdn_url' => 'https://cdn.test',
        'translator-client.metadata_path' => $this->metadataPath,
    ]);
});

afterEach(fn () => File::deleteDirectory($this->metadataPath));

it('fetches a project manifest from the CDN', function () {
    Http::fake(['https://cdn.test/key/manifest.json' => Http::response([
        'project' => ['slug' => 'test-project', 'version' => '1.0.0'],
        'locales' => ['en', 'es'],
    ])]);

    expect($this->service->fetchManifest('key'))
        ->project->slug->toBe('test-project')
        ->locales->toBe(['en', 'es']);
});

it('throws when the manifest cannot be fetched', function () {
    Http::fake(['https://cdn.test/key/manifest.json' => Http::response(null, 404)]);

    $this->service->fetchManifest('key');
})->throws(Exception::class, 'Failed to fetch manifest: HTTP 404');

it('fetches a locale file from the CDN', function () {
    Http::fake(['https://cdn.test/key/en.json' => Http::response(['project' => ['home' => ['title' => 'Welcome']]])]);

    expect($this->service->fetchLocale('key', 'en'))->toBe(['project' => ['home' => ['title' => 'Welcome']]]);
});

it('throws when a locale file cannot be fetched', function () {
    Http::fake(['https://cdn.test/key/en.json' => Http::response(null, 500)]);

    $this->service->fetchLocale('key', 'en');
})->throws(Exception::class, 'Failed to fetch en: HTTP 500');

it('saves and reads back the checksum of a synced locale', function () {
    expect($this->service->getLocalChecksum('key', 'en'))->toBeNull();

    $this->service->saveLocaleMetadata('key', 'en', ['checksum' => 'md5:abc', 'size' => 10]);

    expect($this->service->getLocalChecksum('key', 'en'))->toBe('md5:abc');
});

it('keeps each project apart in the metadata directory', function () {
    expect($this->service->getProjectMetadataPath('key-a'))
        ->not->toBe($this->service->getProjectMetadataPath('key-b'))
        ->toStartWith($this->metadataPath);
});

it('reports the last sync of a project', function () {
    expect($this->service->getLastSync('key'))->toBeNull();

    $this->service->saveProjectMetadata('key', ['project' => ['version' => '1.0.3'], 'locales' => ['en', 'es']]);

    expect($this->service->getLastSync('key'))
        ->version->toBe('1.0.3')
        ->locales->toBe(['en', 'es'])
        ->synced_at->not->toBeNull();
});
