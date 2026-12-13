<?php

namespace Headwires\TranslatorClient\Services\Scanners;

use Headwires\TranslatorClient\Contracts\FileScanner;
use Headwires\TranslatorClient\DTOs\ScanCandidate;

/**
 * Finds the strings in PHP files (and in the class of single-file
 * components) that may be text the user reads. The PHP tokenizer says where
 * each string sits, so what is plainly not user-facing is left out here:
 * strings already translated, keys, log and console output, internal
 * exceptions, and the arguments of calls that take names rather than text
 * (config, routes, queries, views, events...). Which of the rest are worth
 * translating is decided by LangSyncer when the scan is processed.
 */
class PhpScanner implements FileScanner
{
    /**
     * Calls whose string arguments are already translated.
     */
    private const TRANSLATION_CALLS = [
        '__', 'trans', 'trans_choice', 'choice', 'lang::get', 'lang::choice', 'lang::has', 'lang::trans',
        '->trans', '->get_translation', '->translate', '->translatedformat',
    ];

    /**
     * Functions whose string arguments are names, paths, formats or code,
     * never text the user reads.
     */
    private const CODE_FUNCTIONS = [
        'logger', 'info', 'report', 'dump', 'dd', 'ddd', 'ray', 'var_dump', 'error_log', 'printf', 'sprintf',
        'config', 'env', 'route', 'url', 'asset', 'secure_asset', 'secure_url', 'mix', 'vite', 'action', 'to_route',
        'view', 'redirect', 'response', 'storage_path', 'public_path', 'base_path', 'resource_path', 'app_path',
        'database_path', 'lang_path', 'config_path', 'session', 'cache', 'cookie', 'request', 'old', 'app', 'resolve',
        'method_exists', 'property_exists', 'class_exists', 'function_exists', 'interface_exists', 'enum_exists',
        'defined', 'constant', 'define', 'compact', 'extract', 'data_get', 'data_set', 'data_forget', 'array_get',
        'preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'preg_quote', 'preg_grep',
        'str_replace', 'str_ireplace', 'str_contains', 'str_starts_with', 'str_ends_with', 'str_pad', 'str_repeat',
        'explode', 'implode', 'join', 'trim', 'ltrim', 'rtrim', 'strtr', 'substr_count', 'strpos', 'stripos', 'strrpos',
        'date', 'gmdate', 'strtotime', 'mktime', 'date_create', 'number_format', 'json_encode', 'json_decode',
        'in_array', 'array_key_exists', 'array_search', 'array_column', 'array_fill_keys', 'is_a', 'is_subclass_of',
        'hash', 'hash_hmac', 'md5', 'sha1', 'crc32', 'base64_encode', 'header', 'setcookie', 'mb_convert_encoding',
        'iconv', 'htmlspecialchars', 'mb_strtolower', 'mb_strtoupper', 'strtolower', 'strtoupper', 'ucfirst',
        'event', 'broadcast', 'dispatch', 'dispatch_sync', 'now', 'today', 'carbon', 'policy', 'auth', 'gate',
        'collect_keys', 'fopen', 'file_get_contents', 'file_put_contents', 'file_exists',
        'is_file', 'is_dir', 'mkdir', 'unlink', 'glob', 'touch', 'chmod', 'copy', 'rename', 'class_basename',
        'trigger_error', 'assert', 'set_error_handler', 'ini_set', 'ini_get', 'putenv', 'getenv', 'mb_substr',
        'str', 'filter_var', 'parse_url', 'http_build_query', 'urlencode', 'rawurlencode', 'uniqid', 'tap',
        'retry', 'rescue', 'throw_if', 'throw_unless', 'value', 'with', 'optional', 'class_uses_recursive',
        'is_callable', 'call_user_func', 'call_user_func_array', 'array_map', 'usort', 'uasort', 'spl_autoload_register',
    ];

    /**
     * Classes whose static calls never take text (Log::info(), DB::table()).
     */
    private const CODE_CLASSES = [
        'log', 'db', 'schema', 'cache', 'config', 'route', 'storage', 'artisan', 'queue', 'bus', 'event', 'gate',
        'http', 'rule', 'str', 'stringable', 'arr', 'carbon', 'carbonimmutable', 'date', 'blade', 'livewire', 'vite',
        'url', 'view', 'cookie', 'crypt', 'hash', 'app', 'auth', 'password', 'process', 'file', 'redis', 'broadcast',
        'response', 'redirect', 'request', 'number', 'uuid', 'lang', 'js', 'debugbar', 'telescope', 'horizon',
        'pulse', 'sleep', 'context', 'concurrency', 'defer', 'once', 'benchmark', 'pipeline', 'facade', 'volt',
        'folio', 'socialite', 'stripe', 'cashier', 'feature', 'pennant', 'scout', 'sanctum', 'passport', 'model',
        'collection', 'factory', 'seeder', 'migration', 'blueprint', 'testcase', 'artisan', 'env',
    ];

    /**
     * What a call chain starts with when nothing in it takes text:
     * Log::channel('x')->info(), Route::middleware('auth')->prefix('admin').
     */
    private const CODE_ROOTS = [
        'log', 'logger', 'db', 'cache', 'storage', 'schema', 'http', 'redis', 'queue', 'debugbar', 'route', 'artisan',
        'str', 'arr', 'carbon', 'carbonimmutable', 'config', 'url', 'vite', 'blade', 'gate', 'event', 'bus',
        'process', 'file', 'hash', 'crypt', 'cookie', 'request', 'response', 'schedule', 'number', 'context',
        // AI clients: what they take is a prompt, not text for the user
        'prism', 'openai', 'anthropic', 'gemini', 'ollama', 'ai',
    ];

    /**
     * What a chain starts with when ->with() flashes a message or passes
     * data to a view.
     */
    private const REDIRECT_ROOTS = ['redirect', 'back', 'to_route', 'view', 'response', 'inertia'];

    /**
     * Methods whose string arguments are names, columns, keys or formats.
     */
    private const CODE_METHODS = [
        // Queries and collections
        'where', 'orwhere', 'wherein', 'wherenotin', 'wherenull', 'wherenotnull', 'wherehas', 'orwherehas',
        'wheredoesnthave', 'wherebetween', 'wheredate', 'wheremonth', 'whereyear', 'wheretime', 'wherecolumn',
        'whereraw', 'orwhereraw', 'wherejsoncontains', 'wherelike', 'whereany', 'whereall', 'wherenot', 'wherekey',
        'wherebelongsto', 'whererelation', 'wheremorphedto', 'having', 'havingraw', 'orderby', 'orderbydesc',
        'orderbyraw', 'groupby', 'groupbyraw', 'select', 'selectraw', 'addselect', 'join', 'leftjoin', 'rightjoin',
        'crossjoin', 'joinsub', 'pluck', 'value', 'increment', 'decrement', 'latest', 'oldest', 'with', 'withcount',
        'withsum', 'withavg', 'withmax', 'withmin', 'withexists', 'withwhereHas', 'without', 'load', 'loadmissing',
        'loadcount', 'has', 'doesnthave', 'firstwhere', 'sortby', 'sortbydesc', 'keyby', 'only', 'except', 'get',
        'input', 'query', 'post', 'header', 'headers', 'cookie', 'bearertoken', 'file', 'hasfile', 'boolean',
        'string', 'integer', 'float', 'date', 'enum', 'filled', 'missing', 'json', 'merge', 'mergeifmissing',
        'table', 'from', 'into', 'raw', 'column', 'columns', 'cast', 'casts', 'sum', 'avg', 'max', 'min', 'count',
        'exists', 'contains', 'search', 'groupby', 'unique', 'filter', 'map', 'implode', 'explode', 'flatten',
        'chunk', 'each', 'lazy', 'cursor', 'paginate', 'simplepaginate', 'firstorcreate', 'updateorcreate',
        'firstornew', 'updateorinsert', 'upsert', 'insert', 'update', 'create', 'make', 'fill', 'forcefill',
        'setattribute', 'getattribute', 'hasattribute', 'getoriginal', 'isdirty', 'wasChanged', 'wasrecentlycreated',
        'touch', 'relation', 'relationship', 'morphto', 'morphmany', 'morphone', 'belongsto', 'belongstomany',
        'hasmany', 'hasone', 'hasmanythrough', 'hasonethrough', 'getkey', 'offsetget', 'offsetset', 'offsetexists',
        'put', 'push', 'pull', 'forget', 'remember', 'rememberforever', 'flush', 'set', 'add', 'append', 'prepend',
        // Dates and numbers
        'format', 'isoformat', 'createfromformat', 'parse', 'setlocale', 'locale', 'timezone', 'tz', 'settimezone',
        'startof', 'endof', 'diffin', 'tostring',
        // Routing, views and HTTP
        'name', 'middleware', 'prefix', 'domain', 'as', 'uses', 'layout', 'extends', 'section', 'slot', 'view',
        'component', 'route', 'redirect', 'redirectroute', 'to', 'away', 'download', 'streamdownload', 'attach',
        'attachdata', 'attachfromstorage', 'markdown', 'text', 'html', 'from', 'replyto', 'cc', 'bcc', 'tag',
        'metadata', 'withheaders', 'withtoken', 'withbasicauth', 'acceptjson', 'baseurl', 'timeout', 'retry',
        'withoptions', 'asform', 'asjson', 'contenttype', 'accept', 'withbody', 'withquery', 'withcookie', 'cookie',
        // Events, Livewire and Alpine
        'dispatch', 'dispatchto', 'dispatchself', 'dispatchbrowserevent', 'emit', 'emitto', 'emitup', 'emitself',
        'on', 'listen', 'listens', 'js', 'stream', 'redirectroute', 'skiprender', 'reset', 'resetexcept',
        'resetvalidation', 'reseterrorbag', 'fill', 'validateonly', 'pull', 'getpropertyvalue', 'syncinput',
        // Authorization and roles
        'authorize', 'can', 'canany', 'cannot', 'cant', 'allows', 'denies', 'any', 'none', 'check', 'inspect', 'hasrole', 'hasanyrole', 'hasallroles',
        'assignrole', 'removerole', 'givepermissionto', 'haspermissionto', 'authorizeroles',
        // Storage, queues and infrastructure
        'withprompt', 'withsystemprompt', 'usingsystemprompt', 'withmessages', 'prompt', 'systemprompt',
        'disk', 'queue', 'onqueue', 'connection', 'onconnection', 'driver', 'channel', 'store', 'storeas',
        'storepublicly', 'path', 'url', 'temporaryurl', 'delete', 'deletedirectory', 'makedirectory', 'exists',
        'files', 'allfiles', 'directories', 'mimetype', 'mimetypes', 'acceptedfiletypes', 'directory', 'visibility',
        'disk', 'preserveFilenames', 'getclientoriginalname', 'extension', 'call', 'callsilently', 'command',
        'job', 'exec', 'schedule', 'cron', 'dailyat', 'at', 'timezone', 'environments', 'runinbackground',
        'withoutoverlapping', 'ononeserver', 'sendoutputto', 'appendoutputto', 'emailoutputto',
        // Strings and formats
        'replace', 'replacefirst', 'replacelast', 'replacematches', 'match', 'matchall', 'is', 'startswith',
        'endswith', 'before', 'after', 'beforelast', 'afterlast', 'between', 'finish', 'start', 'wrap', 'mask',
        'slug', 'snake', 'kebab', 'camel', 'studly', 'plural', 'singular', 'limit', 'words', 'split', 'padleft',
        'padright', 'padboth', 'trim', 'ltrim', 'rtrim', 'squish', 'swap', 'ascii', 'regex', 'rule', 'rules',
        // Appearance and identity (Filament and similar builders)
        'icon', 'icons', 'iconposition', 'color', 'colors', 'size', 'class', 'classes', 'style', 'extraattributes',
        'id', 'key', 'statepath', 'model', 'record', 'dateformat', 'displayformat', 'timeformat', 'numeric',
        'currency', 'money', 'inputmode', 'autocomplete', 'type', 'step', 'mask', 'alignment', 'width', 'height',
        'maxwidth', 'columnspan', 'grid', 'view', 'viewdata', 'livewire', 'relationship', 'searchable', 'sortable',
        'defaultsort', 'groups', 'group', 'navigationgroup', 'navigationicon', 'activeicon', 'badgecolor', 'tel',
        'email', 'url', 'password', 'default', 'state', 'formatstateusing', 'getstateusing', 'visible', 'hidden',
        'disk', 'imageeditor', 'conversion', 'collection', 'responsiveimages', 'ondelete', 'cascadeondelete',
        'references', 'on', 'constrained', 'foreign', 'foreignid', 'foreignidfor', 'index', 'unique', 'primary',
    ];

    /**
     * Methods and functions whose first string argument (or the one given)
     * is text the user reads.
     */
    private const TEXT_CALLS = [
        // Forms, tables and pages (Filament and similar builders)
        'label' => 0, 'placeholder' => 0, 'helpertext' => 0, 'hint' => 0, 'description' => 0, 'heading' => 0,
        'subheading' => 0, 'title' => 0, 'body' => 0, 'tooltip' => 0, 'badge' => 0,
        'emptystate' => 0, 'confirmationtext' => 0,
        // Mail and notifications
        'subject' => 0, 'line' => 0, 'greeting' => 0, 'salutation' => 0, 'action' => 0, 'introline' => 0,
        'outroline' => 0, 'error' => 0, 'success' => 0, 'warning' => 0, 'info' => 0, 'danger' => 0, 'notify' => 0,
        'message' => 0, 'setTitle' => 0, 'setdescription' => 0, 'setlabel' => 0, 'settitle' => 0,
        // Flash messages, validation and errors shown to the user
        'flash' => 1, 'with' => 1, 'witherrors' => 0, 'withsuccess' => 0, 'witherror' => 0, 'withwarning' => 0,
        'withinfo' => 0, 'withstatus' => 0, 'adderror' => 1, 'add' => 1, 'abort' => 1, 'abort_if' => 2,
        'abort_unless' => 2, 'withmessages' => 0, 'toast' => 0, 'alert' => 0, 'confirm' => 0, 'notification' => 0,
    ];

    /**
     * Endings of method names that hold text: modalHeading, trueLabel,
     * emptyStateDescription, successNotificationTitle...
     */
    private const TEXT_METHOD_ENDING = '/(label|heading|description|title|placeholder|message|tooltip|hint|text|subject|caption|body)$/i';

    /**
     * Named arguments and array keys whose value is text.
     */
    private const TEXT_NAMES = [
        'label', 'title', 'heading', 'subheading', 'description', 'text', 'content', 'message', 'placeholder',
        'subject', 'badge', 'tooltip', 'caption', 'summary', 'help', 'hint', 'body', 'error', 'success', 'warning',
        'info', 'notice', 'button', 'cta', 'question', 'answer', 'excerpt', 'alt', 'confirm', 'empty', 'tagline',
        'subtitle', 'intro', 'lead', 'note', 'status_text', 'action_text', 'actiontext', 'greeting', 'line',
    ];

    /**
     * Variables and properties that hold a prompt for an AI model.
     */
    private const PROMPT_NAME = '/prompt|instruction|system_?message|\bsystem\b/i';

    /**
     * ISO 639-1 codes of the languages apps are most often translated to.
     */
    private const LANGUAGES = 'en|es|pt|fr|it|de|nl|ca|eu|gl|pl|cs|sk|sl|hr|sr|bs|ro|hu|bg|el|tr|ru|uk|be|lt|lv|et|fi|sv|no|nb|nn|da|is|ga|cy|mt|sq|mk|ar|he|fa|ur|hi|bn|ta|te|th|vi|id|ms|tl|zh|ja|ko|sw|af|zu';

    /**
     * Types a value is cast to: 'summary' => 'array' in $casts.
     */
    private const CAST_TYPES = [
        'array', 'string', 'integer', 'int', 'boolean', 'bool', 'float', 'double', 'decimal', 'datetime', 'date',
        'immutable_datetime', 'immutable_date', 'timestamp', 'json', 'object', 'collection', 'encrypted', 'hashed',
    ];

    /**
     * Named arguments and array keys whose value is never text.
     */
    private const CODE_NAMES = [
        'class', 'icon', 'route', 'url', 'href', 'type', 'id', 'key', 'color', 'variant', 'size', 'method', 'action',
        'slug', 'view', 'component', 'driver', 'disk', 'path', 'format', 'date_format', 'event', 'listener',
        'middleware', 'guard', 'table', 'column', 'field', 'model', 'relation', 'name', 'locale', 'lang', 'currency',
        'channel', 'queue', 'connection', 'image', 'src', 'svg', 'style', 'target', 'rel', 'as', 'mode', 'position',
        'align', 'side', 'width', 'height', 'rules', 'rule', 'regex', 'pattern', 'mime', 'extension', 'file',
        'template', 'layout', 'section', 'attribute', 'property', 'value', 'default', 'status', 'state', 'prefix',
        'cast', 'sort', 'order', 'direction', 'operator', 'timezone', 'tz', 'country', 'code', 'token', 'hash',
    ];

    /**
     * Exceptions whose message is shown to the user.
     */
    private const USER_FACING_EXCEPTIONS = [
        'httpexception', 'notfoundhttpexception', 'accessdeniedhttpexception', 'authorizationexception',
        'httpresponseexception', 'badrequesthttpexception', 'unprocessableentityhttpexception',
        'conflicthttpexception', 'toomanyrequestshttpexception', 'serviceunavailablehttpexception',
    ];

    public function getExtensions(): array
    {
        return ['php'];
    }

    public function getFileType(): string
    {
        return 'php';
    }

    public function canHandle(string $filePath): bool
    {
        // Handle .php files but not .blade.php
        return str_ends_with($filePath, '.php') && ! str_ends_with($filePath, '.blade.php');
    }

    public function scanFile(string $filePath, string $content): array
    {
        $candidates = [];
        $skipped = [];
        $fileContext = $this->detectFileContext($filePath, $content);
        $lines = explode("\n", $content);
        $lineStarts = $this->lineStarts($content);
        $console = $this->isConsoleCommand($filePath, $content);

        $strings = PhpStrings::find($content);
        $localised = $this->localisedContainers($strings);
        $prompts = $this->promptContainers($strings);
        $sample = $this->isSampleData($filePath);

        foreach ($strings as $string) {
            // ['en' => 'Order No.', 'pt' => 'Nº Pedido', default => ...]: the
            // app translates these itself.
            if ($string['container'] !== null && isset($localised[$string['container']]) && ! $string['is_key']) {
                $skipped[] = ['text' => $string['text'], 'reason' => 'already_localised', 'line' => $string['line']];

                continue;
            }

            // What an AI model reads: chat messages, content blocks, prompts.
            if (($string['container'] !== null && isset($prompts[$string['container']])) || preg_match(self::PROMPT_NAME, (string) ($string['assigned_to'] ?? '').' '.($string['property'] ?? ''))) {
                $skipped[] = ['text' => $string['text'], 'reason' => 'ai_prompt', 'line' => $string['line']];

                continue;
            }

            // A piece of a concatenation is not text on its own: the whole
            // of it is sent once, its variables as {$...} placeholders
            // ($user->name."'s Team" is "{$user->name}'s Team"), when every
            // part is a string or a plain variable.
            if ($string['chain'] !== null) {
                if ($string['chain']['text'] === null || ! $string['chain']['first']) {
                    $skipped[] = ['text' => $string['text'], 'reason' => 'fragment', 'line' => $string['line']];

                    continue;
                }

                // What is around the variables must read like text: not
                // route('x').'?cancelled=1' or number_format($w).' kg'.
                $static = trim(preg_replace('/\{\$[^{}]*\}|\{\{.*?\}\}/s', ' ', $string['chain']['text']));

                if (! preg_match('/\p{L}{2,}/u', $static) || ((CodeLiteral::isCode($static) || ! preg_match('/\s/u', $static)) && ! preg_match('/^[\p{L}\p{M}\'’ ]+[.!?:…]?$/u', $static)) || preg_match('/^[\p{L}]{1,3}$/u', $static)) {
                    $skipped[] = ['text' => $string['chain']['text'], 'reason' => 'code', 'line' => $string['line']];

                    continue;
                }

                $string['text'] = $string['chain']['text'];
            }

            // Sample and fake data: fixtures, demos, generated test content.
            if ($sample) {
                $skipped[] = ['text' => $string['text'], 'reason' => 'sample_data', 'line' => $string['line']];

                continue;
            }

            $line = $string['line'];
            $text = $string['text'];
            $reason = $this->skipReason($string, $console, $fileContext['type']);

            if ($reason !== null) {
                if (trim($text) !== '') {
                    $skipped[] = ['text' => $text, 'reason' => $reason, 'line' => $line];
                }

                continue;
            }

            $sourceLine = $lines[$line - 1] ?? '';

            $candidates[] = new ScanCandidate(
                file: $filePath,
                line: $line,
                offset: $string['position'] - ($lineStarts[$line - 1] ?? 0),
                text: $text,
                context: trim($sourceLine),
                elementType: $this->elementType($string, $fileContext),
                fileType: $fileContext['type'] !== 'unknown' ? $fileContext['type'] : 'php',
                metadata: [
                    'file_context' => $fileContext,
                    'quote_type' => $string['quote'],
                    'in_method' => $this->methodName($string['call']),
                    'php' => array_filter([
                        'call' => $string['call'],
                        'argument' => $string['argument'],
                        'named' => $string['named'],
                        'key' => $string['key'],
                        'concatenated' => $string['concatenated'] ?: null,
                        'concatenation' => $string['chain'] !== null ?: null,
                        'constant_expression' => $string['constant'] ?: null,
                        'attribute' => $string['attribute'],
                        'multiline' => str_contains($string['raw'], "\n") ?: null,
                        'text_slot' => $this->isTextSlot($string) ?: null,
                    ], fn ($value): bool => $value !== null),
                ]
            );
        }

        return [
            'candidates' => $candidates,
            'skipped' => $skipped,
        ];
    }

    /**
     * The arrays and match blocks keyed by locale ('en', 'pt', 'pt_BR'...),
     * at least two of them: hand-written translations.
     *
     * @return array<int, true>
     */
    private function localisedContainers(array $strings): array
    {
        $keys = [];

        foreach ($strings as $string) {
            if ($string['is_key'] && $string['container'] !== null && preg_match('/^('.self::LANGUAGES.')([_-][A-Za-z]{2})?$/', $string['text'])) {
                $keys[$string['container']][$string['text']] = true;
            }
        }

        return array_map(fn (): bool => true, array_filter($keys, fn (array $locales): bool => count($locales) >= 2));
    }

    /**
     * Arrays that are messages or content blocks for an AI model:
     * ['role' => 'user', 'content' => ...], ['type' => 'text', 'text' => ...].
     *
     * @return array<int, true>
     */
    private function promptContainers(array $strings): array
    {
        $containers = [];
        $previous = null;

        foreach ($strings as $string) {
            if ($previous !== null && $previous['is_key'] && $string['container'] === $previous['container'] && $string['container'] !== null
                && (($previous['text'] === 'role' && in_array($string['text'], ['system', 'user', 'assistant', 'developer'], true))
                    || ($previous['text'] === 'type' && in_array($string['text'], ['text', 'input_text'], true)))) {
                $containers[$string['container']] = true;
            }

            $previous = $string;
        }

        return $containers;
    }

    /**
     * Files of sample or fake data: SampleEmails, FakeInvoiceModelClient,
     * Fixtures, Testing.
     */
    private function isSampleData(string $filePath): bool
    {
        return preg_match('#/(Samples?|Fakes?|Fixtures?|Testing|Factories|Seeders?)/|/(Sample|Fake|Dummy)[A-Z][^/]*\.php$#', $filePath) === 1;
    }

    /**
     * Why a string is not sent, or null when it may be text.
     */
    public function skipReason(array $string, bool $console = false, string $fileType = 'unknown'): ?string
    {
        $text = $string['text'];

        if (mb_strlen(trim($text)) < 2 || ! preg_match('/\p{L}/u', $text)) {
            return 'pattern_match';
        }

        if ($string['is_key'] || $string['in_index'] || ($string['enum_case'] ?? false)) {
            return 'code';
        }

        foreach ($string['calls'] as $call) {
            if ($this->isTranslationCall($call)) {
                return 'already_translated';
            }
        }

        // An Artisan command is for developers: its output, its signature,
        // and the data it writes, which lives in the database rather than in
        // the lang files.
        if ($console) {
            return 'console';
        }

        if ($string['attribute'] !== null && ! $this->isTextAttribute($string)) {
            return 'code';
        }

        if ($this->isInternalException($string['calls'])) {
            return 'exception';
        }

        foreach ($string['calls'] as $index => $call) {
            if ($this->isCodeCall($call, $string['roots'][$index] ?? null)) {
                // A text argument of a text call inside a code call (a
                // validator's messages) is still text.
                if ($index > 0 && $this->isTextSlot($string)) {
                    break;
                }

                // Data handed to a view: view('page', ['title' => '...']).
                if (in_array(strtolower($call), ['view', 'view::make', '->view', '->layoutdata'], true) && $this->isTextSlot($string)) {
                    break;
                }

                return 'non_translatable_context';
            }
        }

        $name = $string['named'] ?? $string['key'];

        if ($name !== null && $this->matchesName($name, self::CODE_NAMES) && ! $this->matchesName($name, self::TEXT_NAMES)) {
            return 'non_translatable_context';
        }

        if ($this->isTextSlot($string)) {
            // In a text slot a single word is a label ("City"), but a key
            // ("nav.projects") is still a key.
            if (in_array(strtolower(trim($text)), self::CAST_TYPES, true)) {
                return 'code';
            }

            return preg_match('/^[\p{L}\p{M}\'’ ]+[.!?:…]?$/u', trim($text)) || ! CodeLiteral::isCode($text) ? null : 'pattern_match';
        }

        // Anywhere else a string is sent when it reads like text, except in
        // services and jobs, where such strings are prompts, log lines and
        // internal messages rather than what the user reads.
        if (in_array($fileType, ['service', 'job'], true)) {
            return 'non_user_facing_file';
        }

        return CodeLiteral::isCode($text) ? 'pattern_match' : null;
    }

    /**
     * Whether the string is where text goes: a text argument of a known
     * call, a text named argument, or the value of a text key.
     */
    private function isTextSlot(array $string): bool
    {
        if ($string['constant'] && $string['attribute'] !== null) {
            return $this->isTextAttribute($string);
        }

        if ($string['named'] !== null && $this->matchesName($string['named'], self::TEXT_NAMES)) {
            return true;
        }

        if ($string['key'] !== null && $string['key'] !== '' && $this->matchesName($string['key'], self::TEXT_NAMES)) {
            return true;
        }

        $call = $string['call'];

        if ($call === null || $string['argument'] === null) {
            return false;
        }

        $method = strtolower($this->methodName($call));
        $expected = array_change_key_case(self::TEXT_CALLS)[$method] ?? null;

        // ->with('status', '...') is a flash message on a redirect or data
        // for a view; on a query it names relations.
        if ($method === 'with' && ! in_array(strtolower((string) $string['root']), self::REDIRECT_ROOTS, true)) {
            return false;
        }

        if ($expected !== null) {
            return $string['argument'] === $expected;
        }

        // A compound name (helperText, modalHeading); a bare ->text('notes')
        // is as often a getter as a setter.
        return $string['argument'] === 0 && str_starts_with($call, '->') && preg_match(self::TEXT_METHOD_ENDING, $method, $ending) === 1 && $ending[0] !== $method;
    }

    /**
     * Livewire's #[Title('...')] and the message of a validation attribute
     * hold text; any other attribute argument is a name or a rule.
     */
    private function isTextAttribute(array $string): bool
    {
        $attribute = strtolower((string) $string['attribute']);

        if ($attribute === 'title') {
            return $string['argument'] === 0 || $string['named'] === 'content';
        }

        if (in_array($attribute, ['validate', 'rule'], true)) {
            return in_array($string['named'], ['message', 'as', 'attribute'], true);
        }

        return false;
    }

    private function isTranslationCall(string $call): bool
    {
        return in_array(strtolower($call), self::TRANSLATION_CALLS, true)
            || in_array('->'.strtolower($this->methodName($call)), ['->trans', '->translate'], true);
    }

    /**
     * Inside "new SomethingException(...)" for an exception the user never
     * reads. The messages of HTTP exceptions and authorization errors are
     * shown, so they are kept.
     */
    private function isInternalException(array $calls): bool
    {
        foreach ($calls as $call) {
            if (! str_starts_with($call, 'new ')) {
                continue;
            }

            $class = strtolower(substr($call, 4));
            $class = substr($class, (int) strrpos('\\'.$class, '\\'));

            if (preg_match('/(exception|error)$/', $class) && ! in_array($class, self::USER_FACING_EXCEPTIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a call takes names or code rather than text.
     */
    private function isCodeCall(string $call, ?string $root): bool
    {
        $lower = strtolower($call);

        if (str_starts_with($lower, 'function ') || str_starts_with($lower, 'new ')) {
            return false;
        }

        // A validator's custom messages and attribute names are text.
        if (in_array($lower, ['validator::make', '->validate', '->validatewithbag', '->validateonly'], true)) {
            return false;
        }

        if (str_contains($lower, '::')) {
            [$class, $method] = explode('::', $lower, 2);

            if (in_array($class, self::CODE_CLASSES, true)) {
                // Session::flash('status', '...') is a message, Session::get() a key.
                return ! ($class === 'session' && $method === 'flash');
            }

            return in_array($method, self::CODE_METHODS, true) && ! isset(array_change_key_case(self::TEXT_CALLS)[$method]);
        }

        if (str_starts_with($lower, '->')) {
            $method = substr($lower, 2);
            $root = strtolower(ltrim((string) $root, '\\'));

            // A chain that starts with a logger or a facade that takes no
            // text: Log::channel('x')->info(), logger()->warning().
            if (in_array($root, self::CODE_ROOTS, true)) {
                return true;
            }

            if (isset(array_change_key_case(self::TEXT_CALLS)[$method]) || preg_match(self::TEXT_METHOD_ENDING, $method)) {
                return false;
            }

            return in_array($method, self::CODE_METHODS, true);
        }

        if (str_starts_with($lower, '$')) {
            return false;
        }

        return in_array($lower, self::CODE_FUNCTIONS, true);
    }

    /**
     * Only the whole name counts: in 'data.*.description' => 'nullable' the
     * key is a field and the value a rule.
     */
    private function matchesName(string $name, array $names): bool
    {
        return in_array(strtolower($name), $names, true);
    }

    /**
     * The method or function a call names: "label" for "->label",
     * "info" for "Log::info".
     */
    private function methodName(?string $call): ?string
    {
        if ($call === null) {
            return null;
        }

        return preg_replace('/^(->|new |function |.*::)/', '', $call);
    }

    /**
     * The element type sent to LangSyncer, which keys and groups by it.
     */
    private function elementType(array $string, array $fileContext): string
    {
        if ($string['attribute'] !== null && strtolower($string['attribute']) === 'title') {
            return 'page_title';
        }

        $call = $string['call'];
        $method = $this->methodName($call);

        if ($call !== null && ($string['argument'] !== null) && $this->isTextSlot($string) && $string['named'] === null) {
            if (in_array(strtolower($method), ['abort', 'abort_if', 'abort_unless'], true) || str_starts_with((string) $call, 'new ')) {
                return 'exception_message';
            }

            return 'method_'.$method;
        }

        if ($string['key'] === 'message' || $string['named'] === 'message') {
            return 'validation_message';
        }

        if (($string['key'] !== null && $this->matchesName($string['key'], self::TEXT_NAMES))
            || ($string['named'] !== null && $this->matchesName($string['named'], self::TEXT_NAMES))) {
            return 'array_label';
        }

        if (in_array($fileContext['type'], ['livewire', 'controller', 'notification', 'mail'], true)) {
            return 'user_facing_string';
        }

        return 'string_literal';
    }

    /**
     * Whether the file is an Artisan command, whose output is for
     * developers.
     */
    private function isConsoleCommand(string $filePath, string $content): bool
    {
        return str_contains($filePath, '/Console/')
            || preg_match('/\bextends\s+\\\\?(?:Illuminate\\\\Console\\\\)?Command\b/', $content) === 1;
    }

    /**
     * Detect the context of the PHP file.
     */
    private function detectFileContext(string $filePath, string $content): array
    {
        $context = [
            'type' => 'unknown',
            'class' => null,
            'namespace' => null,
        ];

        if (preg_match('/namespace\s+([\w\\\\]+);/', $content, $m)) {
            $context['namespace'] = $m[1];
        }

        // The folder says more than what the class implements: a queued
        // notification implements ShouldQueue too.
        $context['type'] = match (true) {
            str_contains($filePath, '/Notifications/') => 'notification',
            str_contains($filePath, '/Mail/') => 'mail',
            str_contains($filePath, '/Livewire/') || str_contains($content, 'extends Component') => 'livewire',
            str_contains($filePath, '/Controllers/') || str_contains($content, 'extends Controller') => 'controller',
            str_contains($filePath, '/Models/') || str_contains($content, 'extends Model') => 'model',
            str_contains($filePath, '/Services/') => 'service',
            str_contains($filePath, '/Jobs/') || str_contains($content, 'implements ShouldQueue') => 'job',
            default => 'unknown',
        };

        if (preg_match('/class\s+(\w+)/', $content, $m)) {
            $context['class'] = $m[1];
        }

        return $context;
    }

    /**
     * The byte offset where each line starts.
     *
     * @return array<int, int>
     */
    private function lineStarts(string $content): array
    {
        $starts = [0];
        $offset = 0;

        while (($offset = strpos($content, "\n", $offset)) !== false) {
            $starts[] = ++$offset;
        }

        return $starts;
    }
}
