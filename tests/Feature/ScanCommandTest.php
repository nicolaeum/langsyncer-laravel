<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The scan command finds strings and leaves every decision to LangSyncer:
 * what is translatable, the keys, and whether the plan includes the scanner.
 * With no answer from the server it shows nothing.
 */
beforeEach(function () {
    Sleep::fake();

    $this->views = sys_get_temp_dir().'/translator-client-scan-'.uniqid();
    File::makeDirectory($this->views, 0755, true);
    File::put($this->views.'/edit.blade.php', <<<'BLADE'
        <h1>Edit your profile</h1>
        <button type="submit">Save changes</button>
        <p>Your changes are saved when you press the button</p>
        <p>Nothing here is translated yet</p>
        BLADE);

    config()->set('translator-internal.api_url', 'https://api.test');
    config()->set('translator-client.projects', [[
        'name' => 'demo',
        'api_key' => 'demo-key',
        'scan_paths' => [$this->views],
    ]]);
});

afterEach(fn () => File::deleteDirectory($this->views));

function serverAnswer(Request $request, bool $access): array
{
    $processed = array_map(fn (array $candidate): array => [
        'text' => $candidate['text'],
        'key' => 'edit.text.'.md5($candidate['text']),
        'value' => $candidate['text'],
        'confidence' => 90,
        'file' => $candidate['file'],
        'line' => $candidate['line'],
    ], $request['candidates']);

    return [
        'has_scanner_access' => $access,
        'preview_limit' => $access ? null : 3,
        'processed' => $access ? $processed : array_slice($processed, 0, 3),
        'skipped' => [],
        'stats' => ['total' => count($processed), 'processed' => count($processed), 'skipped' => 0],
    ];
}

test('without the scanner in the plan it shows the preview the server sent and stores nothing', function () {
    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan', ['--yes' => true])
        ->expectsOutputToContain('Scanner Preview')
        ->expectsOutputToContain('Upgrade to unlock full scanner')
        ->assertExitCode(0);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'analyze-and-store'));
});

test('json output on the free plan does not list more than the preview', function () {
    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan', ['--format' => 'json', '--dry-run' => true])
        ->doesntExpectOutputToContain('"key"')
        ->assertExitCode(0);
});

test('when LangSyncer cannot be reached the scan fails instead of granting access', function () {
    Http::fake(['*' => Http::response(['message' => 'Server Error'], 500)]);

    $this->artisan('translator:scan', ['--yes' => true])
        ->expectsOutputToContain('LangSyncer could not process the scan')
        ->doesntExpectOutputToContain('Upgrade to unlock full scanner')
        ->assertExitCode(1);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'analyze-and-store'));
});

test('with the scanner in the plan it stores what the server keyed', function () {
    Http::fake([
        '*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: true)),
        '*/api/scanner/analyze-and-store' => Http::response(['processed' => 4, 'created' => 4, 'skipped' => 0]),
    ]);

    $this->artisan('translator:scan', ['--yes' => true])
        ->expectsOutputToContain('Created:')
        ->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'analyze-and-store')
        && collect($request['candidates'])->every(fn (array $candidate): bool => str_starts_with($candidate['key'], 'edit.text.')));
});

test('candidates go to the server without keys', function () {
    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan')->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'process-raw')
        && collect($request['candidates'])->every(fn (array $candidate): bool => ! array_key_exists('key', $candidate)));
});

test('a file that is not valid UTF-8 does not break the batch', function () {
    File::put($this->views.'/legacy.blade.php', "<p>Caf\xE9 opening hours</p>");

    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan')->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'process-raw'));
});

test('it says which API URL it connects to', function () {
    config()->set('translator-internal.api_url_configured', true);
    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan')
        ->expectsOutputToContain('Connecting to https://api.test')
        ->doesntExpectOutputToContain('CLI_TRANSLATOR_API_URL is not set')
        ->assertExitCode(0);
});

test('it warns when CLI_TRANSLATOR_API_URL is not set and production is used', function () {
    config()->set('translator-internal.api_url', 'https://api.langsyncer.com');
    config()->set('translator-internal.api_url_configured', false);
    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan')
        ->expectsOutputToContain('Connecting to https://api.langsyncer.com')
        ->expectsOutputToContain('CLI_TRANSLATOR_API_URL is not set in .env, so the production default (https://api.langsyncer.com) is used')
        ->assertExitCode(0);
});

test('an API key the server does not know fails naming the URL it connected to', function () {
    Http::fake(['*' => Http::response(['error' => 'Project not found'], 404)]);

    $this->artisan('translator:scan', ['--yes' => true])
        ->expectsOutputToContain('The API key is not valid for https://api.test')
        ->doesntExpectOutputToContain('Resource not found')
        ->assertExitCode(1);
});

test('candidates go to the server with their path relative to the app', function () {
    // The testbench app lives under vendor/, which the scanner skips, so
    // the app is pointed at a folder of its own.
    $base = sys_get_temp_dir().'/translator-client-app-'.uniqid();
    File::makeDirectory($base.'/resources/views', 0755, true);
    File::put($base.'/resources/views/welcome.blade.php', '<h1>Welcome to the app</h1>');
    $original = $this->app->basePath();
    $this->app->setBasePath($base);
    config()->set('translator-client.projects.0.scan_paths', ['resources/views']);

    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    try {
        $this->artisan('translator:scan')->assertExitCode(0);
    } finally {
        $this->app->setBasePath($original);
        File::deleteDirectory($base);
    }

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'process-raw')
        && collect($request['candidates'])->pluck('file')->all() === ['resources/views/welcome.blade.php']);
});

test('the app name is not sent: it is a brand', function () {
    config()->set('app.name', 'Oceanic Saunas');
    File::put($this->views.'/footer.blade.php', <<<'BLADE'
        <img src="/logo.png" alt="Oceanic Saunas">
        <p>&copy; {{ date('Y') }} Oceanic Saunas.</p>
        <p>Oceanic Saunas ships to all of Europe</p>
        BLADE);

    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    $this->artisan('translator:scan')->assertExitCode(0);

    Http::assertSent(function (Request $request): bool {
        $texts = collect($request['candidates'])->pluck('text');

        return str_contains($request->url(), 'process-raw')
            && $texts->contains('Oceanic Saunas ships to all of Europe')
            && ! $texts->contains('Oceanic Saunas')
            && ! $texts->contains(fn (string $text): bool => str_contains($text, '©'));
    });
});

test('the name in composer.json is a brand too, a skeleton name is not', function () {
    $base = sys_get_temp_dir().'/translator-client-brand-'.uniqid();
    File::makeDirectory($base.'/resources/views/components', 0755, true);
    File::put($base.'/composer.json', '{"name": "acme/oceanic-saunas"}');
    File::put($base.'/resources/views/footer.blade.php', "<p>Oceanic <span class=\"text-gold\">Saunas</span></p>\n<p>Laravel Starter Kit</p>");
    File::put($base.'/resources/views/components/app-logo.blade.php', '<span aria-hidden="true">romus</span>');
    $original = $this->app->basePath();
    $this->app->setBasePath($base);
    config()->set('app.name', 'Laravel');
    config()->set('translator-client.projects.0.scan_paths', ['resources/views']);

    Http::fake(['*/api/scanner/process-raw' => fn (Request $request) => Http::response(serverAnswer($request, access: false))]);

    try {
        $this->artisan('translator:scan')->assertExitCode(0);
    } finally {
        $this->app->setBasePath($original);
        File::deleteDirectory($base);
    }

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'process-raw')
        && collect($request['candidates'])->pluck('text')->all() === ['Laravel Starter Kit']);
});
