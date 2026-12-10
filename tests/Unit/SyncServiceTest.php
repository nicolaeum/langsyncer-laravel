<?php

use Headwires\TranslatorClient\Services\SyncService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/translator-client-sync-'.uniqid();
    config([
        'translator-internal.cdn_url' => 'https://cdn.test',
        'translator-client.metadata_path' => "{$this->root}/meta",
    ]);

    Http::fake([
        'https://cdn.test/key/manifest.json' => Http::response([
            'locales' => ['en'],
            'files' => ['en' => ['checksum' => 'md5:one', 'size' => 10]],
        ]),
        'https://cdn.test/key/en.json' => Http::response([
            'project' => ['home' => ['title' => 'Welcome', 'points.rules' => 'One rule', 'points.variety' => 'Variety']],
        ]),
    ]);
});

afterEach(fn () => File::deleteDirectory($this->root));

it('writes into the app lang directory by default', function () {
    expect(config('translator-client.projects.0.path'))->toBe(lang_path());
});

it('syncs a locale again when a file it wrote was removed or edited', function () {
    $sync = app(SyncService::class);
    $file = "{$this->root}/lang/en/home.php";

    expect($sync->syncLocale('key', 'en', "{$this->root}/lang"))->toBeGreaterThan(0)
        ->and($sync->syncLocale('key', 'en', "{$this->root}/lang"))->toBe(0);

    File::put($file, "<?php\n\nreturn [];\n");
    expect($sync->syncLocale('key', 'en', "{$this->root}/lang"))->toBeGreaterThan(0)
        ->and((require $file)['title'])->toBe('Welcome');

    File::delete($file);
    expect($sync->syncLocale('key', 'en', "{$this->root}/lang"))->toBeGreaterThan(0)
        ->and(File::exists($file))->toBeTrue();
});

it('writes dot-notation keys as nested arrays, so a parent key returns its list', function () {
    app(SyncService::class)->syncLocale('key', 'en', "{$this->root}/lang");

    expect(require "{$this->root}/lang/en/home.php")->toBe([
        'title' => 'Welcome',
        'points' => ['rules' => 'One rule', 'variety' => 'Variety'],
    ]);
});
