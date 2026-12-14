<?php

use Headwires\TranslatorClient\DTOs\ScanCandidate;
use Headwires\TranslatorClient\Services\Scanners\PhpScanner;

/**
 * The PHP scanner reads files with the PHP tokenizer, so it knows the call,
 * argument or array key each string belongs to. The snippets come from real
 * Laravel apps (Filament panels, Livewire components, notifications,
 * Artisan commands).
 */
function phpTexts(string $path, string $code): array
{
    return array_map(fn (ScanCandidate $candidate): string => $candidate->text, (new PhpScanner)->scanFile($path, $code)['candidates']);
}

function phpCandidate(string $path, string $code, string $text): ?ScanCandidate
{
    return collect((new PhpScanner)->scanFile($path, $code)['candidates'])->firstWhere('text', $text);
}

test('labels of form and table builders are sent, even when they are one word', function () {
    $texts = phpTexts('app/Filament/Resources/OrderResource.php', <<<'PHP'
        <?php
        class OrderResource extends Resource
        {
            public static function table(Table $table): Table
            {
                return $table->filters([
                    Tables\Filters\TernaryFilter::make('completed')
                        ->label('Completed')
                        ->placeholder('All')
                        ->trueLabel('Only completed'),
                    TextInput::make('billing.city')->label('City')->maxLength(255),
                    Textarea::make('note')->helperText('It goes in the internal notes of the order.'),
                ]);
            }
        }
        PHP);

    expect($texts)->toBe(['Completed', 'All', 'Only completed', 'City', 'It goes in the internal notes of the order.']);
});

test('a label that is a translation key is not sent', function () {
    $texts = phpTexts('app/Providers/MenuServiceProvider.php', <<<'PHP'
        <?php
        $menu->item('projects')->label('nav.projects')->icon('folder');
        PHP);

    expect($texts)->toBe([]);
});

test('mail and notification lines are sent from a queued notification', function () {
    $texts = phpTexts('app/Notifications/Quota/AiQuotaWarningNotification.php', <<<'PHP'
        <?php
        class AiQuotaWarningNotification extends Notification implements ShouldQueue
        {
            public function toMail($notifiable): MailMessage
            {
                return (new MailMessage)
                    ->subject('AI Translation Quota Warning')
                    ->line('Consider upgrading your plan.')
                    ->action('View Usage', url('/translator/analytics'));
            }
        }
        PHP);

    expect($texts)->toBe(['AI Translation Quota Warning', 'Consider upgrading your plan.', 'View Usage']);
});

test('flash messages, toasts and validation errors are sent, their keys are not', function () {
    $texts = phpTexts('app/Livewire/Cruds/Suppliers/Edit.php', <<<'PHP'
        <?php
        class Edit extends Component
        {
            public function save()
            {
                session()->flash('success', 'Los datos se han guardado correctamente');
                Flux::toast(variant: 'success', text: 'Supplier saved');
                $this->addError('email', 'That email is already taken');
                return redirect()->route('suppliers.index')->with('status', 'Saved');
            }
        }
        PHP);

    expect($texts)->toBe(['Los datos se han guardado correctamente', 'Supplier saved', 'That email is already taken', 'Saved']);
});

test('eager loading is not a flash message', function () {
    $texts = phpTexts('app/Livewire/PromotionalMaterials/Table.php', <<<'PHP'
        <?php
        $materials = $promotionalMaterial->with('materialType', 'therapeuticArea')->get();
        PHP);

    expect($texts)->toBe([]);
});

test('log lines, console output and internal exceptions are not sent', function () {
    $texts = phpTexts('app/Services/PayPalService.php', <<<'PHP'
        <?php
        class PayPalService
        {
            public function capture()
            {
                Log::warning('PayPal answered without a capture.', ['order' => $id]);
                Log::channel('payments')->error('PayPal refused the capture');
                logger()->info('Capture retried');
                throw new RuntimeException('The PayPal answer has no capture id.');
            }
        }
        PHP);

    expect($texts)->toBe([]);
});

test('an artisan command sends nothing: its output and data are for developers', function () {
    $texts = phpTexts('app/Console/Commands/ImportHousehold.php', <<<'PHP'
        <?php
        class ImportHousehold extends Command
        {
            protected $signature = 'household:import {slug}';

            protected $description = 'Import a household from a JSON file';

            public function handle(): int
            {
                $this->error("No household with the slug \"{$slug}\".");
                $this->components->info('Imported the household.');
                $this->line('Nothing else to do.');

                return self::SUCCESS;
            }
        }
        PHP);

    expect($texts)->toBe([]);
});

test('the messages of http errors and aborts are sent', function () {
    $texts = phpTexts('app/Http/Controllers/DocumentationController.php', <<<'PHP'
        <?php
        class DocumentationController extends Controller
        {
            public function show($page)
            {
                abort_unless($page, 404, 'This page does not exist.');
                abort(403, 'You cannot see this page.');
                throw new HttpException(410, 'This page is gone.');
            }
        }
        PHP);

    expect($texts)->toBe(['This page does not exist.', 'You cannot see this page.', 'This page is gone.']);
});

test('strings in calls that take names are not sent', function () {
    $texts = phpTexts('app/Livewire/Dashboard.php', <<<'PHP'
        <?php
        class Dashboard extends Component
        {
            public function render()
            {
                $users = User::where('first name', 'like', "%{$this->search}%")->orderByRaw('created_at desc')->get();
                $date = $user->created_at->format('j M Y');
                $this->dispatch('close-modal', name: "leave-team-{$teamId}");
                return view('livewire.dashboard', ['title' => 'Your dashboard']);
            }
        }
        PHP);

    expect($texts)->toBe(['Your dashboard']);
});

test('validation rules are not sent, custom validation messages are', function () {
    $texts = phpTexts('app/Livewire/Cruds/Countries/Country.php', <<<'PHP'
        <?php
        class Country extends Component
        {
            protected $rules = ['data.*.description' => 'nullable', 'name' => 'required|string'];

            public function save()
            {
                $this->validate(
                    ['email' => 'required|email'],
                    ['email.required' => 'We need your email to send the receipt']
                );
                Validator::make($data, $rules, ['name.max' => 'The name is too long'])->validate();
            }
        }
        PHP);

    expect($texts)->toBe(['We need your email to send the receipt', 'The name is too long']);
});

test('strings in services are sent only where text goes', function () {
    $texts = phpTexts('app/Services/Recipes/RecipeGenerator.php', <<<'PHP'
        <?php
        class RecipeGenerator
        {
            public function prompt()
            {
                $prompt = "Write in plain British English. Use every ingredient this time.";
                Notification::make()->title('Recipe ready')->send();
            }
        }
        PHP);

    expect($texts)->toBe(['Recipe ready']);
});

test('strings already translated are not sent', function () {
    $texts = phpTexts('app/Livewire/Settings.php', <<<'PHP'
        <?php
        Flux::toast(text: __('Your settings were saved'));
        $label = trans_choice('{1} One dish|[2,*] :count dishes', $count);
        $title = __('Welcome :name', ['name' => 'Guest user']);
        PHP);

    expect($texts)->toBe([]);
});

test('text in attributes, constants and defaults is marked as a constant expression', function () {
    $code = <<<'PHP'
        <?php
        new #[Title('Profile settings')] class extends Component {
            public string $heading = 'Your profile';

            protected static ?string $navigationLabel = 'Old Shop Orders';

            public function greet(string $greeting = 'Hello there'): string
            {
                return 'Welcome back';
            }
        };
        PHP;

    $path = 'resources/views/pages/settings/⚡profile.blade.php';

    expect(phpCandidate($path, $code, 'Profile settings')->elementType)->toBe('page_title')
        ->and(phpCandidate($path, $code, 'Profile settings')->metadata['php']['constant_expression'])->toBeTrue()
        ->and(phpCandidate($path, $code, 'Your profile')->metadata['php']['constant_expression'])->toBeTrue()
        ->and(phpCandidate($path, $code, 'Old Shop Orders')->metadata['php']['constant_expression'])->toBeTrue()
        ->and(phpCandidate($path, $code, 'Hello there')->metadata['php']['constant_expression'])->toBeTrue()
        ->and(phpCandidate($path, $code, 'Welcome back')->metadata['php'])->not->toHaveKey('constant_expression');
});

test('other attributes hold names and rules, not text', function () {
    $texts = phpTexts('app/Livewire/Teams.php', <<<'PHP'
        <?php
        #[Layout('layouts.app')]
        class Teams extends Component
        {
            #[Validate('required|min:3', message: 'Give your team a longer name')]
            public string $name = '';

            #[On('team-created')]
            public function refresh() {}
        }
        PHP);

    expect($texts)->toBe(['Give your team a longer name']);
});

test('a string with a quoted string inside its placeholders is read whole', function () {
    $texts = phpTexts('app/Livewire/Dish.php', <<<'PHP'
        <?php
        class Dish extends Component
        {
            public function label()
            {
                return "Dish: {$dish->getAttribute("name_{$locale}")} is ready to cook";
            }
        }
        PHP);

    expect($texts)->toBe(['Dish: {$dish->getAttribute("name_{$locale}")} is ready to cook']);
});

test('the offset and line of a candidate point at its opening quote', function () {
    $code = "<?php\nclass A extends Component\n{\n    public function save()\n    {\n        session()->flash('status', 'Saved it');\n    }\n}\n";
    $candidate = phpCandidate('app/Livewire/A.php', $code, 'Saved it');
    $line = explode("\n", $code)[$candidate->line - 1];

    expect($candidate->line)->toBe(6)
        ->and(substr($line, $candidate->offset, 10))->toBe("'Saved it'")
        ->and($candidate->metadata['php']['text_slot'])->toBeTrue();
});

test('enum case values, casts and getters named text are not sent', function () {
    $texts = phpTexts('app/Enums/OrganizationPermission.php', <<<'PHP'
        <?php
        enum OrganizationPermission: string
        {
            case Manage = 'manage organization';
            case ReadReports = 'read organization reports';

            public function label(): string
            {
                return match ($this) {
                    self::Manage => 'Manage the organization',
                    self::ReadReports => 'Read its reports',
                };
            }
        }

        class Snapshot extends Model
        {
            protected $casts = ['summary' => 'array'];

            public function parse()
            {
                $this->currency = $this->text('currency', $original['currency'] ?? null);
                $field->helperText('Shown under the field');
            }
        }
        PHP);

    expect($texts)->toBe(['Manage the organization', 'Read its reports', 'Shown under the field']);
});

test('arrays and match blocks keyed by locale are already translations', function () {
    $texts = phpTexts('app/Http/Controllers/OrderPdfController.php', <<<'PHP'
        <?php
        class OrderPdfController extends Controller
        {
            public function labels($locale)
            {
                $title = match ($locale) {
                    'en' => 'Purchase Order',
                    'pt' => 'Ordem de Compra',
                    'fr' => 'Bon de Commande',
                    default => 'Pedido de Compra',
                };
                $price = ['it' => 'Prezzo Unit.', 'pt_BR' => 'Preço Unit.'];
                $status = ['open' => 'Still open', 'closed' => 'Closed for good'];
            }
        }
        PHP);

    expect($texts)->toBe(['Still open', 'Closed for good']);
});

test('prompts and messages for an AI model are not sent', function () {
    $texts = phpTexts('app/Livewire/InvoiceParser.php', <<<'PHP'
        <?php
        class InvoiceParser extends Component
        {
            public function parse()
            {
                $prompt = "Write in plain British English.";
                $prompt .= "\nThe family refuses: {$dislikes}. Work around it.";
                $blocks = [['type' => 'text', 'text' => 'Parse this invoice and extract the data in JSON.']];
                $messages = [['role' => 'user', 'content' => 'Translate the next lines into Spanish.']];
                $answer = Prism::text()->withSystemPrompt('You are a careful translator.')->asText();
                session()->flash('status', 'The invoice was read.');
            }
        }
        PHP);

    expect($texts)->toBe(['The invoice was read.']);
});

test('sample and fake data are not sent', function () {
    $code = "<?php\nclass SampleEmails\n{\n    public function quote()\n    {\n        return ['note' => 'As we said on the phone, delivery is free.', 'company' => 'Balness Spa Lda'];\n    }\n}\n";

    expect(phpTexts('app/Support/SampleEmails.php', $code))->toBe([])
        ->and(phpTexts('app/Support/Emails.php', $code))->toContain('As we said on the phone, delivery is free.');
});

test('a concatenation is sent whole with its variables, never a piece of it', function () {
    $texts = phpTexts('app/Livewire/Concerns/HasTeams.php', <<<'PHP'
        <?php
        trait HasTeams
        {
            public function createPersonalTeam(): void
            {
                $name = $this->user->name."'s Team";
                $error = 'Error: '.$e->getMessage();
                $label = 'Imported '.count($rows).' rows';
                session()->flash('status', 'Saved '.$this->count.' of '.$total.' items.');
            }
        }
        PHP);

    expect($texts)->toBe(["{\$this->user->name}'s Team", 'Error: {$e->getMessage()}', 'Imported {{ count($rows) }} rows', 'Saved {$this->count} of {$total} items.']);
});

test('a concatenation that is a url or a unit is not text', function () {
    $texts = phpTexts('app/Livewire/Settings/Subscription.php', <<<'PHP'
        <?php
        class Subscription extends Component
        {
            public function checkout()
            {
                $cancel = route('settings.subscription').'?cancelled=1';
                $weight = number_format($weight / 1000, 2).' kg';
            }
        }
        PHP);

    expect($texts)->toBe([]);
});
