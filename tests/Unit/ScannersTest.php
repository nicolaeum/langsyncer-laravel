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

    expect(textsFound($result))->not->toContain('Edit your profile')
        ->not->toContain('Nothing to see');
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
    $result = (new PhpScanner)->scanFile('app/Livewire/Cleanup.php', <<<'PHP'
        <?php
        class Cleanup extends Component
        {
            public function cancel()
            {
                $state = 'Cancelled.';
                session()->flash('status', 'Done!');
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

    expect(textsFound($result))->toContain('Dashboard', 'Your household was saved')
        ->not->toContain('The owner cannot be renamed')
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

test('blade: inline php blocks are not read as text', function () {
    $result = (new BladeScanner)->scanFile('resources/views/group.blade.php', <<<'BLADE'
        <?php if ($expandable && $heading): ?>
            <p>Shown when expanded</p>
        <?php else: ?>
        <?php
            $label = 'Some internal value';
        ?>
        <?php endif; ?>
        BLADE);

    expect(textsFound($result))->toBe(['Shown when expanded']);
});

test('blade: an inline @php directive does not hide the rest of the template', function () {
    $result = (new BladeScanner)->scanFile('resources/views/footer.blade.php', <<<'BLADE'
        @php($current = 'some value here')
        <p>Choose your language</p>
        @php
            $other = 'Another internal value';
        @endphp
        <p>Thanks for visiting</p>
        BLADE);

    expect(textsFound($result))->toBe(['Choose your language', 'Thanks for visiting']);
});

test('blade: comments spanning several lines are not scanned', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        {{--
            <p>This old heading is gone</p>
            'A quoted note'
        --}}
        <!--
            <p>Neither is this one</p>
            "Another quoted note"
        -->
        <p>Visible paragraph</p>
        BLADE);

    expect(textsFound($result))->toBe(['Visible paragraph']);
});

test('blade: javascript in alpine and bound attributes is not read as text, even across lines', function () {
    $result = (new BladeScanner)->scanFile('resources/views/menu.blade.php', <<<'BLADE'
        <div
            x-data="{
                open: false,
                toggle() { this.open = ! this.open }
            }"
            @click.outside="open = false; $dispatch('menu-closed')"
            x-init="routes = { options: '{{ route($optionsRoute) }}' }"
            :class="{ 'bg-zinc-100 dark:bg-zinc-800': open }"
            x-on:keydown.escape="open = false"
        >
            <button @click="toggle()">Open the menu</button>
        </div>
        BLADE);

    expect(textsFound($result))->toBe(['Open the menu']);
});

test('blade: text literals inside bound attributes are still found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <flux:input wire:model="name" :label="'Household name'" />
        <flux:input wire:model="email" :label="__('Email address')" />
        BLADE);

    expect(textsFound($result))->toContain('Household name')
        ->not->toContain('Email address');
});

test('blade: the attributes of a tag split over several lines are not plain text', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <flux:input
            type="email"
            placeholder="email@example.com"
            {{ $attributes->merge(['class' => 'w-full']) }}
        />
        <p>Save your changes</p>
        BLADE);

    $plainText = collect($result['candidates'])
        ->filter(fn (ScanCandidate $candidate): bool => $candidate->metadata['is_plain_text'] ?? false)
        ->pluck('text')
        ->all();

    expect($plainText)->toBe(['Save your changes']);
});

test('blade: an email address is not taken for a blade directive', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <input type="email" placeholder="email@example.com">
        <p>Write to support@example.com for help</p>
        @if ($user) <p>Welcome back</p> @endif
        BLADE);

    expect(textsFound($result))
        ->toContain('email@example.com', 'Write to support@example.com for help', 'Welcome back')
        ->not->toContain('email.com')
        ->not->toContain('Write to support.com for help')
        ->and(collect(textsFound($result))->filter(fn (string $text): bool => str_contains($text, '$user')))->toBeEmpty();
});

test('blade: literals inside an attribute value are marked as such', function () {
    $result = (new BladeScanner)->scanFile('resources/views/edit.blade.php', <<<'BLADE'
        <x-sortable hint="Drag to reorder" />
        <input placeholder="Your full name">
        <p>{{ $user->name ?: 'Anonymous user' }}</p>
        BLADE);

    expect(candidateFor($result, 'Drag to reorder')->metadata['in_attribute'])->toBeTrue()
        ->and(candidateFor($result, 'Your full name')->metadata['in_attribute'])->toBeTrue()
        ->and(candidateFor($result, 'Your full name')->elementType)->toBe('placeholder')
        ->and(candidateFor($result, 'Anonymous user')->metadata['in_attribute'])->toBeFalse();
});

test('blade: directives and echoes spanning several lines are not plain text', function () {
    $result = (new BladeScanner)->scanFile('resources/views/card.blade.php', <<<'BLADE'
        @props([
            'decorative' => true,
        ])
        <div @class([
            'border border-dashed' => $isProposed,
            'text-zinc-500' => $percent >= 80,
        ])>
            <span>Tonight's dinner</span>
            {{ $remaining === 0
                ? __('No recipes left today.')
                : $conflict->label() }}
        </div>
        BLADE);

    $plainText = collect($result['candidates'])
        ->filter(fn (ScanCandidate $candidate): bool => $candidate->metadata['is_plain_text'] ?? false)
        ->pluck('text')
        ->all();

    expect($plainText)->toBe(["Tonight's dinner"]);
});

test('blade: values of attributes that never hold text are not sent', function () {
    $result = (new BladeScanner)->scanFile('resources/views/panel.blade.php', <<<'BLADE'
        <div class="flex gap-2" id="main-panel" data-test="save button" role="dialog" wire:key="panel one">
            <a href="/teams/new team" target="_blank" rel="noopener noreferrer">Create a team</a>
            <flux:button variant="primary" icon="check" size="sm" wire:click="save" type="submit">Save changes</flux:button>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14" /></svg>
            <input name="email" autocomplete="email" inputmode="email">
            <flux:radio value="light mode" icon="sun" />
            <text text-anchor="end" dominant-baseline="middle"></text>
            <flux:sidebar collapsible="mobile" />
            <x-week-selector route="shopping" />
        </div>
        BLADE);

    expect(textsFound($result))->toBe(['Create a team', 'Save changes']);
});

test('blade: text attributes and unknown attributes are still sent', function () {
    $result = (new BladeScanner)->scanFile('resources/views/panel.blade.php', <<<'BLADE'
        <flux:heading description="Manage your household" />
        <flux:input label="Email" placeholder="Your email" aria-label="Email address" />
        <x-card badge="New" tooltip="More details" />
        BLADE);

    expect(textsFound($result))->toContain('Manage your household', 'Email', 'Your email', 'Email address', 'New', 'More details');
});

test('blade: single words and identifiers inside echoes and directive arguments are not sent', function () {
    $result = (new BladeScanner)->scanFile('resources/views/panel.blade.php', <<<'BLADE'
        @props(['decorative' => true, 'size' => 'text-2xl'])
        @include('partials.header', ['title' => 'Welcome back'])
        <p>{{ $user->name ?? 'Anonymous user' }}</p>
        <p>{{ $status === 'active' ? $user->email : config('app.name') }}</p>
        <p>{{ __('Saved.') }} {{ trans_choice('{1} One dish|[2,*] :count dishes', $count) }}</p>
        BLADE);

    expect(textsFound($result))->toBe(['Welcome back', 'Anonymous user']);
});

test('blade: class lists in @class, ->class() and class keys are not sent', function () {
    $result = (new BladeScanner)->scanFile('resources/views/panel.blade.php', <<<'BLADE'
        <div @class(['bg-zinc-100 text-zinc-600' => $active, 'opacity-50'])></div>
        <a {{ $attributes->class(['inline-flex items-baseline font-bold']) }}></a>
        <input {{ $attributes->merge(['class' => 'w-full rounded-lg', 'type' => 'text']) }}>
        BLADE);

    expect(textsFound($result))->toBe([]);
});

test('blade: an attribute holding only an echo is read by what the echo holds', function () {
    $result = (new BladeScanner)->scanFile('resources/views/panel.blade.php', <<<'BLADE'
        <input placeholder="{{ __('e.g., MacBook Pro, iPhone') }}">
        <div title="{{ $title ?? 'Untitled document' }}"></div>
        BLADE);

    expect(textsFound($result))->toBe(['Untitled document']);
});

test('php: keys with wildcards, regular expressions and SQL are not sent', function () {
    $result = (new PhpScanner)->scanFile('app/Livewire/EditDish.php', <<<'PHP'
        <?php
        class EditDish extends Component
        {
            public function save()
            {
                $rules = ['form.lines.*.quantity' => 'required|numeric'];
                preg_match('/^form\.lines\.(\d+)\.ingredient_id$/', $key);
                preg_match('#^\d{4}-\d{2}-\d{2}$#i', $date);
                $pattern = '^\d+ items left$';
                Invitation::whereRaw('LOWER(email) = ?', [$email]);
                DB::select('SELECT * FROM users WHERE id = ?', [$id]);
                $this->info('Update your profile');
                $this->error('Delete this dish?');
            }
        }
        PHP);

    expect(textsFound($result))->toBe(['Update your profile', 'Delete this dish?']);
});

test('blade: a code block is not text, inline code stays inside its sentence', function () {
    $result = (new BladeScanner)->scanFile('resources/views/tools/plural-tester.blade.php', <<<'BLADE'
        <pre><code class="language-bash">curl --request POST \
            --header "Accept: application/json"</code></pre>
        <p>Press <kbd>Ctrl K</kbd> to search</p>
        <p>Laravel's <code>trans_choice()</code> picks between forms.</p>
        BLADE);

    expect(textsFound($result))
        ->not->toContain('curl --request POST \\')
        ->not->toContain('Accept: application/json')
        ->not->toContain('Ctrl K')
        ->toContain('Press <kbd>Ctrl K</kbd> to search', "Laravel's <code>trans_choice()</code> picks between forms.");
});

test('blade: sections and stacks of styles and scripts are not text', function () {
    $result = (new BladeScanner)->scanFile('resources/views/demo/welcome.blade.php', <<<'BLADE'
        @section('styles')
            .door-form, .inline-form { margin: 0; }
            .peek h3 { margin-top: 0; }
        @endsection
        @push('scripts')
            if (p.price <= 0) return 'On request';
        @endpush
        <h1>Welcome to the demo</h1>
        BLADE);

    expect(textsFound($result))->toBe(['Welcome to the demo']);
});

test('blade: event handler attributes are JavaScript, their dialog texts are still found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/livewire/account/orders.blade.php', <<<'BLADE'
        <tr onmouseover="this.style.backgroundColor='var(--color-warm-bg)'" onmouseout="this.style.backgroundColor='transparent'">
        <a onclick="return confirm('Are you sure you want to delete this file?')">Delete</a>
        BLADE);

    expect(textsFound($result))->toBe(['Are you sure you want to delete this file?', 'Delete']);
});

test('blade: quotes inside a paragraph are punctuation, not strings', function () {
    $result = (new BladeScanner)->scanFile('resources/views/legal/terms.blade.php', <<<'BLADE'
        <p>By accessing or using the website ("Service"), you agree to these Terms ("Terms").</p>
        <x-card title="Our terms" :description="'Read them carefully'" />
        BLADE);

    expect(textsFound($result))
        ->toContain('Our terms', 'Read them carefully')
        ->not->toContain('Service')
        ->not->toContain('Terms');
});

test('the api docs scribe generates are not scanned', function () {
    $directory = sys_get_temp_dir().'/translator-client-scribe-'.uniqid();
    mkdir($directory.'/resources/views/scribe', 0755, true);
    file_put_contents($directory.'/resources/views/scribe/index.blade.php', '<h1>Authenticating requests</h1>');
    file_put_contents($directory.'/resources/views/home.blade.php', '<h1>Welcome home</h1>');

    try {
        $candidates = (new SourceScanner)->scanPaths([$directory.'/resources/views'])->candidates;

        expect(array_map(fn (ScanCandidate $candidate): string => $candidate->text, $candidates))->toBe(['Welcome home']);
    } finally {
        unlink($directory.'/resources/views/scribe/index.blade.php');
        unlink($directory.'/resources/views/home.blade.php');
        rmdir($directory.'/resources/views/scribe');
        rmdir($directory.'/resources/views');
        rmdir($directory.'/resources');
        rmdir($directory);
    }
});

test('blade: text around echoes is sent whole, echoes included', function () {
    $result = (new BladeScanner)->scanFile('resources/views/tools/convert.blade.php', <<<'BLADE'
        <h1>Convert {{ $from }} to {{ $to }}</h1>
        <p>{{ $count }} new images</p>
        <p>{{ __('Total') }}: {{ $count }} items</p>
        BLADE);

    expect(textsFound($result))
        ->toContain('Convert {{ $from }} to {{ $to }}', '{{ $count }} new images')
        ->not->toContain("{{ __('Total') }}: {{ \$count }} items");
});

test('blade: strings in a bound attribute spanning several lines are found', function () {
    $result = (new BladeScanner)->scanFile('resources/views/livewire/items-table.blade.php', <<<'BLADE'
        <x-table-actions :items="array_filter([
            $canEdit ? ['label' => 'Edit item', 'icon' => 'settings'] : null,
        ])" />
        BLADE);

    expect(textsFound($result))->toContain('Edit item');
});

test('blade: the text of wire:confirm is found, other wire attributes are not', function () {
    $result = (new BladeScanner)->scanFile('resources/views/livewire/timetable-status-control.blade.php', <<<'BLADE'
        <flux:button wire:click="publish" wire:target="publish lessons" wire:confirm="Publish this timetable? Teachers see it at once.">Publish</flux:button>
        BLADE);

    expect(textsFound($result))->toContain('Publish this timetable? Teachers see it at once.', 'Publish')
        ->not->toContain('publish lessons');
});
