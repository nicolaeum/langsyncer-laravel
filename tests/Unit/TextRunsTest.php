<?php

use Headwires\TranslatorClient\DTOs\ScanCandidate;
use Headwires\TranslatorClient\Services\Scanners\BladeScanner;

/**
 * Visible text is found as whole sentences: across lines, inline markup and
 * echoes. Snippets from real templates (onboarding emails, admin menus,
 * breadcrumbs, legal pages).
 */
function sentences(string $template): array
{
    return array_map(
        fn (ScanCandidate $candidate): string => $candidate->text,
        array_values(array_filter(
            (new BladeScanner)->scanFile('resources/views/emails/onboarding/import-help.blade.php', $template)['candidates'],
            fn (ScanCandidate $candidate): bool => $candidate->metadata['is_plain_text'] ?? false,
        )),
    );
}

test('a sentence with inline markup is one candidate that keeps the markup', function () {
    expect(sentences('<li><strong>Upload a folder.</strong> Drop your whole <code>lang/</code> directory in.</li>'))
        ->toBe(['<strong>Upload a folder.</strong> Drop your whole <code>lang/</code> directory in.']);
});

test('a sentence over several lines is one candidate with its whitespace collapsed', function () {
    $candidates = (new BladeScanner)->scanFile('resources/views/emails/onboarding/go-live.blade.php', <<<'BLADE'
        <p style="margin:0 0 16px;">
            Your translations are in {{ $account->name }}. Here is the part that changes how
            you work.
        </p>
        BLADE)['candidates'];

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->text)->toBe('Your translations are in {{ $account->name }}. Here is the part that changes how you work.')
        ->and($candidates[0]->line)->toBe(2)
        ->and($candidates[0]->metadata['end_line'])->toBe(3)
        ->and($candidates[0]->metadata)->not->toHaveKey('html');
});

test('an element around the whole text is not part of it', function () {
    expect(sentences('<p><strong>Note</strong></p>'))->toBe(['Note']);
});

test('elements side by side with no text between them are separate labels', function () {
    expect(sentences(<<<'BLADE'
        <div><span>Name</span><span>Type</span><span>Starts</span></div>
        <a href="#"><i class="fas fa-cart"></i> <span class="menu-text">Returns</span></a>
        <p><span class="text-muted">On duty:</span> {{ $names }}</p>
        <nav><a href="/">Home</a> <span>/</span> <a href="/alternatives">Alternatives</a></nav>
        BLADE))->toBe(['Name', 'Type', 'Starts', 'Returns', 'On duty:', 'Home', 'Alternatives']);
});

test('a sentence ends at a block element, a component, a directive and a translated echo', function () {
    expect(sentences(<<<'BLADE'
        <p>First part <div>Second part</div></p>
        <p>Before the button <x-button>Click</x-button> after it</p>
        <p>Shown @if ($admin) to admins @endif always</p>
        <p>{{ __('Total') }}: five items</p>
        BLADE))->toBe(['First part', 'Second part', 'Before the button', 'Click', 'after it', 'Shown', 'to admins', 'always', ': five items']);
});

test('an inline element with behaviour ends the sentence', function () {
    expect(sentences('<p>Read the terms <a href="#" wire:click="open">here</a> first</p>'))
        ->toBe(['Read the terms', 'here', 'first']);
});

test('text that is only code is not a sentence', function () {
    expect(sentences('<p><code>php artisan migrate</code></p>'))->toBe([]);
});

test('entities are decoded in plain text and kept in text with markup', function () {
    expect(sentences("<p>Terms &amp; conditions</p>\n<p>Read the <a href=\"/t\">terms</a> &amp; conditions</p>"))
        ->toBe(['Terms & conditions', 'Read the <a href="/t">terms</a> &amp; conditions']);
});
