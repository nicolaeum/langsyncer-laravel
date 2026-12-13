<?php

use Headwires\TranslatorClient\Services\FileRewriter;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

/**
 * Applying a change must always leave valid code: each occurrence is
 * rewritten for where it sits, and what cannot be rewritten safely is left
 * as it is and reported.
 */
beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/translator-client-rewriter-'.uniqid();
    File::makeDirectory($this->directory, 0755, true);
});

afterEach(fn () => File::deleteDirectory($this->directory));

/**
 * Write a file, apply one change at the line where $text first appears, and
 * return the result and the new content.
 *
 * @return array{0: array, 1: string}
 */
function rewrite(string $directory, string $name, string $content, string $text, string $key = 'app.text', ?string $finalValue = null, array $params = [], ?int $line = null): array
{
    File::put($path = $directory.'/'.$name, $content);
    $line ??= collect(explode("\n", $content))->search(fn (string $line): bool => str_contains($line, $text)) + 1;

    $result = (new FileRewriter)->apply([[
        'id' => 'review-1',
        'key' => $key,
        'value' => $text,
        'final_value' => $finalValue ?? $text,
        'params' => $params,
        'locations' => [['file' => $path, 'line' => $line]],
    ]]);

    return [$result, File::get($path)];
}

/**
 * Whether a Blade template compiles to PHP that parses.
 */
function compilesToValidPhp(string $blade): bool
{
    // Component tags need their classes; what matters here is the PHP the
    // echoes and directives compile to.
    Blade::withoutComponentTags();

    try {
        token_get_all(Blade::compileString($blade), TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
}

test('text between tags becomes an echo', function () {
    [$result, $content] = rewrite($this->directory, 'edit.blade.php', "<div>\n    <h1>Edit your profile</h1>\n</div>", 'Edit your profile');

    expect($content)->toBe("<div>\n    <h1>{{ __('app.text') }}</h1>\n</div>")
        ->and($result['applied'])->toBe(['review-1' => 1])
        ->and(compilesToValidPhp($content))->toBeTrue();
});

test('text on its own line inside a multi-line element becomes an echo', function () {
    [, $content] = rewrite($this->directory, 'edit.blade.php', "<button>\n    Save changes\n</button>", 'Save changes');

    expect($content)->toBe("<button>\n    {{ __('app.text') }}\n</button>");
});

test('an attribute or component prop gets an echo in its value', function (string $line, string $text, string $expected) {
    [, $content] = rewrite($this->directory, 'edit.blade.php', $line, $text);

    expect($content)->toBe($expected)
        ->and(compilesToValidPhp($content))->toBeTrue();
})->with([
    'placeholder' => ['<input type="text" placeholder="Your full name">', 'Your full name', '<input type="text" placeholder="{{ __(\'app.text\') }}">'],
    'flux label' => ['<flux:input wire:model="code" label="OTP Code" />', 'OTP Code', '<flux:input wire:model="code" label="{{ __(\'app.text\') }}" />'],
    'heading prop' => ['<x-settings.layout heading="Appearance" subheading="Update your settings">', 'Appearance', '<x-settings.layout heading="{{ __(\'app.text\') }}" subheading="Update your settings">'],
    'wire:confirm' => ['<button wire:click="delete" wire:confirm="Are you sure?">x</button>', 'Are you sure?', '<button wire:click="delete" wire:confirm="{{ __(\'app.text\') }}">x</button>'],
]);

test('a string in an echo or a bound component prop becomes a call', function (string $line, string $text, string $expected) {
    [, $content] = rewrite($this->directory, 'edit.blade.php', $line, $text);

    expect($content)->toBe($expected)
        ->and(compilesToValidPhp($content))->toBeTrue();
})->with([
    'echo' => ["<p>{{ \$user->name ?: 'Anonymous user' }}</p>", 'Anonymous user', "<p>{{ \$user->name ?: __('app.text') }}</p>"],
    'bound prop' => ["<flux:input wire:model=\"name\" :label=\"'Household name'\" />", 'Household name', "<flux:input wire:model=\"name\" :label=\"__('app.text')\" />"],
    'directive' => ["@include('partials.header', ['title' => 'Welcome back'])", 'Welcome back', "@include('partials.header', ['title' => __('app.text')])"],
    'echo in an attribute' => ["<div title=\"{{ \$title ?? 'Untitled document' }}\"></div>", 'Untitled document', "<div title=\"{{ \$title ?? __('app.text') }}\"></div>"],
]);

test('a string in Alpine or an event handler becomes a JavaScript value', function (string $line, string $text, string $expected) {
    [, $content] = rewrite($this->directory, 'edit.blade.php', $line, $text);

    expect($content)->toBe($expected)
        ->and(compilesToValidPhp($content))->toBeTrue();
})->with([
    'x-text' => ["<span x-text=\"saved ? 'Saved' : ''\"></span>", 'Saved', "<span x-text=\"saved ? {{ \\Illuminate\\Support\\Js::from(__('app.text')) }} : ''\"></span>"],
    'onclick' => ["<a onclick=\"return confirm('Delete this file?')\">x</a>", 'Delete this file?', "<a onclick=\"return confirm({{ \\Illuminate\\Support\\Js::from(__('app.text')) }})\">x</a>"],
    'alpine bound attribute' => ["<div :title=\"'More details'\"></div>", 'More details', "<div :title=\"{{ \\Illuminate\\Support\\Js::from(__('app.text')) }}\"></div>"],
]);

test('a string in a php class becomes a call', function () {
    [, $content] = rewrite($this->directory, 'Edit.php', "<?php\nclass Edit\n{\n    public function save()\n    {\n        session()->flash('status', 'Your post was published');\n    }\n}\n", 'Your post was published');

    expect($content)->toContain("session()->flash('status', __('app.text'));");
    token_get_all($content, TOKEN_PARSE);
});

test('a page title in a php attribute is left as it is and reported', function () {
    $component = "<?php\n\nuse Livewire\\Component;\n\nnew #[Title('Dashboard')] class extends Component {\n    public string \$heading = 'Dashboard';\n}; ?>\n\n<div><h1>Dashboard</h1></div>\n";

    [$result, $content] = rewrite($this->directory, '⚡dashboard.blade.php', $component, 'Dashboard');

    expect($content)->toBe($component)
        ->and($result['applied'])->toBe([])
        ->and($result['skipped'][0]['reason'])->toContain('PHP attribute');
});

test('the template of a single-file component is rewritten as blade, its class as php', function () {
    $component = "<?php\n\nnew class extends Component {\n    public function save() { session()->flash('status', 'Saved it'); }\n}; ?>\n\n<div>\n    <h1>Create a household</h1>\n</div>\n";

    File::put($path = $this->directory.'/⚡household.blade.php', $component);
    (new FileRewriter)->apply([
        ['id' => '1', 'key' => 'a.saved', 'value' => 'Saved it', 'params' => [], 'locations' => [['file' => $path, 'line' => 4]]],
        ['id' => '2', 'key' => 'a.title', 'value' => 'Create a household', 'params' => [], 'locations' => [['file' => $path, 'line' => 8]]],
    ]);

    expect(File::get($path))
        ->toContain("session()->flash('status', __('a.saved'));")
        ->toContain("<h1>{{ __('a.title') }}</h1>");
});

test('text in scripts, styles and comments is left as it is', function () {
    $template = "<script>alert('Saved it')</script>\n{{-- <p>Saved it</p> --}}\n";

    [$result, $content] = rewrite($this->directory, 'edit.blade.php', $template, 'Saved it');

    expect($content)->toBe($template)
        ->and($result['skipped'])->toHaveCount(1);
});

test('a word inside a longer word is not replaced', function () {
    [$result, $content] = rewrite($this->directory, 'edit.blade.php', '<p>Saved</p>', 'Save');

    expect($content)->toBe('<p>Saved</p>')
        ->and($result['total_changes'])->toBe(0);
});

test('placeholders take the values the original text had', function () {
    [, $content] = rewrite($this->directory, 'edit.blade.php', '<span>25 hrs ago</span>', '25 hrs ago', 'app.ago', ':count hrs ago', ['count']);

    expect($content)->toBe("<span>{{ __('app.ago', ['count' => '25']) }}</span>")
        ->and(compilesToValidPhp($content))->toBeTrue();
});

test('placeholders of a php string with variables take the variables', function () {
    [, $content] = rewrite(
        $this->directory,
        'Notice.php',
        "<?php\n\$message = \"Imported {\$count} recipes for {\$team->name}.\";\n",
        'Imported {$count} recipes for {$team->name}.',
        'app.imported',
        'Imported :count recipes for :team.',
        ['count', 'team'],
    );

    expect($content)->toBe("<?php\n\$message = __('app.imported', ['count' => \$count, 'team' => \$team->name]);\n");
    token_get_all($content, TOKEN_PARSE);
});

test('a php string with variables and no placeholders is left as it is', function () {
    $code = "<?php\n\$message = \"Imported {\$count} recipes.\";\n";

    [$result, $content] = rewrite($this->directory, 'Notice.php', $code, 'Imported {$count} recipes.');

    expect($content)->toBe($code)
        ->and($result['skipped'][0]['reason'])->toContain('variables');
});

test('a relative path is resolved against the app', function () {
    $relative = 'resources/views/translator-client-rewriter-'.uniqid().'.blade.php';
    File::ensureDirectoryExists(dirname(base_path($relative)));
    File::put(base_path($relative), '<h1>Welcome home</h1>');

    try {
        (new FileRewriter)->apply([['id' => '1', 'key' => 'a.welcome', 'value' => 'Welcome home', 'params' => [], 'locations' => [['file' => $relative, 'line' => 1]]]]);

        expect(File::get(base_path($relative)))->toBe("<h1>{{ __('a.welcome') }}</h1>");
    } finally {
        File::delete(base_path($relative));
    }
});

test('text around echoes is replaced whole, with the echoes as placeholders', function () {
    [, $content] = rewrite($this->directory, 'convert.blade.php', "<h1>\n    Convert {{ \$from }} to {{ \$to }}\n</h1>", 'Convert {{ $from }} to {{ $to }}', 'tools.convert', 'Convert :from to :to', ['from', 'to']);

    expect($content)->toBe("<h1>\n    {{ __('tools.convert', ['from' => \$from, 'to' => \$to]) }}\n</h1>")
        ->and(compilesToValidPhp($content))->toBeTrue();
});

test('an attribute whose text starts with an echo gets the call in its value', function () {
    [, $content] = rewrite($this->directory, 'card.blade.php', '<img src="/logo.png" alt="{{ config(\'app.name\') }} logo">', "{{ config('app.name') }} logo", 'app.logo', ':name logo', ['name']);

    expect($content)->toBe('<img src="/logo.png" alt="{{ __(\'app.logo\', [\'name\' => config(\'app.name\')]) }}">')
        ->and(compilesToValidPhp($content))->toBeTrue();
});

test('placeholders split where the echoes are, even side by side', function () {
    [, $content] = rewrite($this->directory, 'plan.blade.php', '<p>Due {{ $item->due_on }}{{ $week }}</p>', 'Due {{ $item->due_on }}{{ $week }}', 'app.due', 'Due :due_on:week', ['due_on', 'week']);

    expect($content)->toBe("<p>{{ __('app.due', ['due_on' => \$item->due_on, 'week' => \$week]) }}</p>");
});

test('text that is not an expression is passed as a literal, and in a php string braces are text', function () {
    [, $content] = rewrite($this->directory, 'Terms.php', "<?php\n\$t = 'Text inside {{ }} is fine';\n", 'Text inside {{ }} is fine', 'app.terms', 'Text inside :value is fine', ['value']);

    expect($content)->toBe("<?php\n\$t = __('app.terms', ['value' => '{{ }}']);\n");
    token_get_all($content, TOKEN_PARSE);
});

test('a string that cuts through an echo is left as it is', function () {
    $template = "<div x-text=\"eur ? '{{ \$pack->price('eur') }}/1k' : ''\"></div>";

    [$result, $content] = rewrite($this->directory, 'pricing.blade.php', $template, ') }}/1k');

    expect($content)->toBe($template)
        ->and($result['total_changes'])->toBe(0);
});

/**
 * Render a template before and after the rewrite, with the translation
 * holding the original text, and say whether the output is the same.
 */
function rendersTheSame(string $before, string $after, string $key, string $value, array $data): bool
{
    [$group, $item] = explode('.', $key, 2);
    app('translator')->addLines([$group.'.'.$item => $value], 'en');

    $normalise = fn (string $html): string => trim(preg_replace('/\s+/', ' ', $html));

    return $normalise(Blade::render($before, $data)) === $normalise(Blade::render($after, $data));
}

test('a sentence with markup is printed raw, its echoes escaped, and renders the same', function () {
    $template = "<li><strong>Upload a folder.</strong> Drop {{ \$name }}'s whole <code>lang/</code> directory in.</li>";
    $text = "<strong>Upload a folder.</strong> Drop {{ \$name }}'s whole <code>lang/</code> directory in.";
    $final = "<strong>Upload a folder.</strong> Drop :name's whole <code>lang/</code> directory in.";

    [, $content] = rewrite($this->directory, 'help.blade.php', $template, $text, 'onboarding.upload', $final, ['name']);

    expect($content)->toBe("<li>{!! __('onboarding.upload', ['name' => e(\$name)]) !!}</li>")
        ->and(compilesToValidPhp($content))->toBeTrue()
        ->and(rendersTheSame($template, $content, 'onboarding.upload', $final, ['name' => '<b>Ann</b>']))->toBeTrue();
});

test('a sentence over several lines is found with any whitespace between its words', function () {
    $template = "<p>\n    Here is the part that changes how\n    you work.\n</p>";

    [$result, $content] = rewrite($this->directory, 'go-live.blade.php', $template, 'Here is the part that changes how you work.', 'onboarding.go_live', line: 2);

    expect($content)->toBe("<p>\n    {{ __('onboarding.go_live') }}\n</p>")
        ->and($result['applied'])->toBe(['review-1' => 1]);
});

test('plain text is found with the entities it has in the source', function () {
    [, $content] = rewrite($this->directory, 'terms.blade.php', '<p>Terms &amp; conditions</p>', 'Terms & conditions', 'legal.terms');

    expect($content)->toBe("<p>{{ __('legal.terms') }}</p>");
});

test('a concatenation is replaced whole, its variables passed as placeholders', function () {
    [, $content] = rewrite(
        $this->directory,
        'HasTeams.php',
        "<?php\n\$name = \$this->user->name.\"'s Team\";\n",
        "{\$this->user->name}'s Team",
        'teams.personal',
        ":name's Team",
        ['name'],
        line: 2,
    );

    expect($content)->toBe("<?php\n\$name = __('teams.personal', ['name' => \$this->user->name]);\n");
    token_get_all($content, TOKEN_PARSE);
});

test('a concatenation with an expression in it passes the expression on', function () {
    [, $content] = rewrite($this->directory, 'Import.php', "<?php\n\$label = 'Imported '.count(\$rows).' rows';\n", 'Imported {{ count($rows) }} rows', 'import.done', 'Imported :count rows', ['count'], line: 2);

    expect($content)->toBe("<?php\n\$label = __('import.done', ['count' => count(\$rows)]);\n");
});
