<?php

use Headwires\TranslatorClient\DTOs\ScanCandidate;
use Headwires\TranslatorClient\Services\Scanners\BladeScanner;
use Headwires\TranslatorClient\Services\Scanners\PhpScanner;
use Headwires\TranslatorClient\Services\Scanners\VoltScanner;
use Headwires\TranslatorClient\Services\SourceScanner;

/**
 * The scanners only extract: which strings, where, in what kind of element,
 * with what context. Deciding which ones are worth translating is
 * LangSyncer's job (process-raw); here only what is plainly not text is
 * left out.
 */
function textsFound(array $result): array
{
    return array_map(fn (ScanCandidate $candidate): string => $candidate->text, $result['candidates']);
}

test('blade: visible text and translatable attributes are found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <h1>Edit your profile</h1>
        <input type="text" placeholder="Your full name">
        <button>Save changes</button>
        BLADE);

    expect(textsFound($result))->toContain('Edit your profile', 'Your full name', 'Save changes');
});

test('blade: text already wrapped in a translation call is not found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <h1>{{ __('Edit your profile') }}</h1>
        <p>@lang('Nothing to see')</p>
        BLADE);

    expect(textsFound($result))->not->toContain('Edit your profile', 'Nothing to see');
});

test('blade: strings without letters are not found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <p>12345</p>
        <p>---</p>
        BLADE);

    expect(textsFound($result))->toBe([]);
});

test('blade: candidates carry their element type and surrounding context', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', '<button>Save changes</button>');

    $candidate = collect($result['candidates'])->firstWhere('text', 'Save changes');

    expect($candidate->elementType)->toBe('button')
        ->and($candidate->context)->toContain('<button>');
});

test('php: a sentence in a controller is found with its line as context', function () {
    $result = (new PhpScanner)->scanFile('app/Http/Controllers/PostController.php', <<<'PHP'
        <?php
        class PostController
        {
            public function store()
            {
                return back()->with('status', 'Your post was published');
            }
        }
        PHP);

    $candidate = collect($result['candidates'])->firstWhere('text', 'Your post was published');

    expect($candidate)->not->toBeNull()
        ->and($candidate->context)->toContain("->with('status'");
});

test('php: single identifiers are not sent', function () {
    $result = (new PhpScanner)->scanFile('app/Http/Controllers/PostController.php', <<<'PHP'
        <?php
        class PostController
        {
            public function store()
            {
                $a = 'status';
                $b = 'posts.index';
                $c = 'App\Models\Post';
                $d = 'required|string|max:255';
                $e = 'exports/posts.csv';
                return 'Your post was published';
            }
        }
        PHP);

    expect(textsFound($result))->toBe(['Your post was published']);
});

test('php: comments are not scanned', function () {
    $result = (new PhpScanner)->scanFile('app/Http/Controllers/PostController.php', <<<'PHP'
        <?php
        class PostController
        {
            // 'This comment is not text'
            /**
             * 'Neither is this docblock'
             */
            public function store()
            {
                return 'Your post was published';
            }
        }
        PHP);

    expect(textsFound($result))->toBe(['Your post was published']);
});

test('php: a one-word sentence is still sent', function () {
    $result = (new PhpScanner)->scanFile('app/Console/Commands/Cleanup.php', <<<'PHP'
        <?php
        class Cleanup
        {
            public function handle()
            {
                $this->info('Cancelled.');
                $this->info('Done!');
            }
        }
        PHP);

    expect(textsFound($result))->toBe(['Cancelled.', 'Done!']);
});

test('blade: the context never cuts a character in half', function () {
    // Accented characters around the text, so a 100-byte window falls in
    // the middle of one whatever the offset.
    $padding = str_repeat('á', 120);
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', "<p>{$padding}</p>\n<input placeholder=\"Your full name\">\n<p>{$padding}</p>");

    foreach ($result['candidates'] as $candidate) {
        expect(mb_check_encoding($candidate->context, 'UTF-8'))->toBeTrue();
    }
});

/**
 * Scan a file the way translator:scan does: SourceScanner picks the scanner.
 */
function scanThroughSourceScanner(string $fileName, string $content): array
{
    $directory = sys_get_temp_dir().'/translator-client-scanners-'.uniqid();
    mkdir($directory);
    file_put_contents($path = $directory.'/'.$fileName, $content);

    try {
        return ['candidates' => (new SourceScanner)->scanPaths([$path])->candidates];
    } finally {
        unlink($path);
        rmdir($directory);
    }
}

function candidateFor(array $result, string $text): ?ScanCandidate
{
    return collect($result['candidates'])->firstWhere('text', $text);
}

const LIVEWIRE_COMPONENT = <<<'BLADE'
<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    public string $teamName = '';

    public function save(): void
    {
        $this->validate(['teamName' => ['required', 'string', 'max:255']]);

        if ($this->teamName === 'owner') {
            throw new RuntimeException('The owner cannot be renamed');
        }

        session()->flash('status', 'Your household was saved');
    }
}; ?>

<div class="flex justify-end">
    <h1>Create a new household</h1>
</div>
BLADE;

test('livewire: the class at the top of a single-file component is not read as template text', function () {
    $result = scanThroughSourceScanner('⚡household.blade.php', LIVEWIRE_COMPONENT);

    expect(textsFound($result))
        ->not->toContain('use Livewire\Component;')
        ->not->toContain('public function save(): void')
        ->not->toContain('}; ?>')
        ->and(collect(textsFound($result))->filter(fn (string $text): bool => str_contains($text, '$this->')))->toBeEmpty();
});

test('livewire: the class of a single-file component is scanned with the PHP rules', function () {
    $result = scanThroughSourceScanner('⚡household.blade.php', LIVEWIRE_COMPONENT);

    expect(textsFound($result))->toContain('Dashboard', 'The owner cannot be renamed', 'Your household was saved')
        ->not->toContain('teamName')
        ->not->toContain('required')
        ->not->toContain('owner')
        ->and(candidateFor($result, 'Your household was saved')->line)->toBe(17)
        ->and(candidateFor($result, 'Your household was saved')->fileType)->toBe('livewire');
});

test('livewire: the template of a single-file component is scanned with the Blade rules', function () {
    $result = scanThroughSourceScanner('⚡household.blade.php', LIVEWIRE_COMPONENT);

    expect(candidateFor($result, 'Create a new household'))->not->toBeNull()
        ->and(candidateFor($result, 'Create a new household')->line)->toBe(22)
        ->and(candidateFor($result, 'Create a new household')->fileType)->toBe('volt');
});

test('livewire: a template that starts with a PHP block is handled as a component, a plain one is not', function () {
    $directory = sys_get_temp_dir().'/translator-client-scanners-'.uniqid();
    mkdir($directory);
    file_put_contents($component = $directory.'/⚡household.blade.php', LIVEWIRE_COMPONENT);
    file_put_contents($view = $directory.'/edit.blade.php', '<h1>Edit your profile</h1>');

    try {
        expect((new VoltScanner)->canHandle($component))->toBeTrue()
            ->and((new VoltScanner)->canHandle($view))->toBeFalse();
    } finally {
        unlink($component);
        unlink($view);
        rmdir($directory);
    }
});
