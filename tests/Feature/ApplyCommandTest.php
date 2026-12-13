<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Only the reviews whose text was replaced are marked as applied: one left
 * as it is (a PHP attribute) stays pending on LangSyncer.
 */
test('only the reviews that were rewritten are marked as applied', function () {
    $directory = sys_get_temp_dir().'/translator-client-apply-'.uniqid();
    File::makeDirectory($directory, 0755, true);
    File::put($component = $directory.'/⚡dashboard.blade.php', "<?php\n\nnew #[Title('Dashboard')] class extends Component {}; ?>\n\n<h1>Your week</h1>\n");

    config()->set('translator-internal.api_url', 'https://api.test');
    config()->set('translator-client.projects', [['name' => 'demo', 'api_key' => 'demo-key']]);

    Http::fake([
        '*/api/scanner/pending-apply*' => Http::response(['total' => 2, 'changes' => [
            ['id' => 'title', 'key' => 'dashboard.title', 'value' => 'Dashboard', 'final_value' => 'Dashboard', 'params' => [], 'locations' => [['file' => $component, 'line' => 3]]],
            ['id' => 'heading', 'key' => 'dashboard.heading', 'value' => 'Your week', 'final_value' => 'Your week', 'params' => [], 'locations' => [['file' => $component, 'line' => 5]]],
        ]]),
        '*/api/scanner/mark-applied' => Http::response(['success' => true, 'applied' => 1]),
    ]);

    try {
        $this->artisan('translator:apply', ['--yes' => true])
            ->expectsOutputToContain('left as it is')
            ->assertExitCode(0);

        expect(File::get($component))->toContain("#[Title('Dashboard')]")
            ->toContain("<h1>{{ __('dashboard.heading') }}</h1>");

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'mark-applied')
            && $request['review_ids'] === ['heading']);
    } finally {
        File::deleteDirectory($directory);
    }
});
