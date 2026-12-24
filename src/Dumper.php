<?php

/**
 * Inane: Dumper
 *
 * A little tool to help with debugging by writing a `var_dump` like message unobtrusively into a collapsible panel at the bottom of a page.
 *
 * $Id$
 *
 * $Date$
 *
 * PHP version 8.5
 *
 * @author   Philip Michael Raab<philip@cathedral.co.za>
 * @package  inanepain\dumper
 * @category dumper
 *
 * @license  UNLICENSE
 * @license  https://unlicense.org/UNLICENSE UNLICENSE
 */

declare(strict_types = 1);

namespace Inane\Dumper;

use Inane\Cli\Shell;
use Inane\Stdlib\{
    Array\OptionsInterface,
    Exception\JsonException,
    Exception\ReflectionException,
    Exception\RuntimeException,
    Highlight,
    Options,
    Parser\ObjectParser};
use ReflectionClass;
use ReflectionFunction;

use function array_combine;
use function array_filter;
use function array_key_exists;
use function array_shift;
use function basename;
use function count;
use function debug_backtrace;
use function dirname;
use function file;
use function file_get_contents;
use function fopen;
use function function_exists;
use function fwrite;
use function gettype;
use function implode;
use function in_array;
use function is_bool;
use function is_callable;
use function is_null;
use function is_string;
use function ob_flush;
use function ob_start;
use function preg_match;
use function set_exception_handler;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function strtolower;
use function strtoupper;
use function var_export;

use const ARRAY_FILTER_USE_KEY;
use const false;
use const PHP_EOL;
use const true;

/**
 * Dumper
 *
 * A simple dump tool that neatly stacks its collapsed dumps on the bottom of the page.
 *
 * @todo    : move the two rendering methods into their own classes. allow for custom renderers.
 * TODO: version bump
 *
 * @version $Version$
 */
final class Dumper {
    /**
     * Single instance of Dumper
     */
    private static Dumper $instance;

    // @formatter:off
    /**
     * Colour codes for console
     *
     * @since 1.14.0
     *
     * @var array<string, string>
     *
     */
    private static array $consoleColours = [
            'reset'   => "\033[0m",     # console default
            'dumper'  => "\033[35m",    # magenta
            'label'   => "\033[36m",    # cyan
            'file'    => "\033[97m",    # white
            'line'    => "\033[31m",    # red
            'divider' => "\033[33m",    # yellow
        ];

    // @formatter:on

    /**
     * Enable or Disable Dumper
     *
     * true: normal functionality of Dumper
     * false: stops dumper writing to the page. instant quiet.
     *
     * PS: this effect manual calls to write dumps as well.
     */
    public static bool $enabled = true;

    /**
     * Render with dumper expander
     *
     * @since 1.8.0
     */
    public static bool $expanded = false;

    /**
     * Determines the writer instance to be used for output.
     *  - null: No writer instance is set by default.
     * It can be dynamically assigned based on the specific requirements of the process.
     */
    public static ?string $writer = null;

    /**
     * An array of writers used for various output streams.
     *  - 'stdout': Writer for standard output stream.
     *  - 'stderr': Writer for standard error stream.
     *  - 'output': Writer for general output.
     * Each writer can be:
     *  - An instance of a writer object.
     *  - null: Indicates that no writer is assigned for the respective stream.
     */
    protected array $writers = [
        'stdout' => null,
        'stderr' => null,
        'output' => null,
    ];

    /**
     * Gets the output stream writer. Determines the appropriate writer based on the set writer,
     * the context (CLI or HTTP), and available writers.
     *  - If a writer is explicitly defined and exists in the available writers, it uses that writer.
     *  - If no writer is defined but the process is running in CLI mode, it defaults to 'stderr'.
     *  - Otherwise, it uses the default 'output'.
     *
     * The writer stream is opened lazily using `fopen` on the respective stream.
     *
     * @return resource The file pointer resource for the selected output stream.
     *
     * @throws RuntimeException If the stream cannot be opened or is invalid.
     */
    protected mixed $out {
        get {
            $writer = 'output';
            if (self::$writer !== null) {
                if (!array_key_exists(self::$writer, $this->writers)) self::$writer = null;
                else $writer = self::$writer;
            } elseif (self::isCli()) $writer = 'stderr';

            return $this->writers[$writer] ??= fopen("php://$writer", 'wb');
        }
    }

    /**
     * Use php's var_export to generate a dump
     *
     * default: Dumper parses variables itself,
     *  you can, however, have it use `var_export` instead
     *  by setting this to `true`
     *
     */
    public
    static bool $useVarExport = false;

    /**
     * The maximum depth to parse when dumping data structures.
     *
     * Provided as a convenience method.
     *
     * @since version bump
     *
     * @see   ObjectParser
     *
     * @var int
     */
    public int $parseDepth {
        get => $this->parseDepth ??= ObjectParser::$depth;
        set {
            $this->parseDepth = $value;
        }
    }

    /**
     * If dumps should be buffered until the end of the process and shown together at the end.
     *  - true: Buffer dumps until the end of the process and show them together at the end.
     *  - false: Disable buffering and show dumps immediately.
     *  - null: Dynamic: CLI = false & HTTP = true.
     */
    public static ?bool $bufferOutput = null;

    /**
     * Additional Dump Types allowed
     *
     * @var Type[]
     */
    public static array $additionalTypes = [Type::Exception];

    /**
     * Colours used for display
     */
    public static Highlight $highlight = Highlight::CURRENT;

    /**
     * Instantiated Silences
     *
     * @since 1.10.0
     */
    protected static Options $silences;

    /**
     * The collected dumps
     */
    protected static array $dumps = [];

    /**
     * Running in the console
     *
     * @return bool
     */
    protected static function isCli(): bool {
        return (PHP_SAPI === 'cli');
    }

    /**
     * Register Dumper as the exception handler
     *
     * @since 1.15.0
     *
     * @return void
     */
    public static function setExceptionHandler(): void {
        @set_exception_handler([
            __CLASS__,
            'dump',
        ]);
    }

    /**
     * Enables the extra dump types: Warning, Deprecated, Todo, Note, Fix and Hack.
     *
     * These types are not written to output by default. `Type::Silence` is not enabled by this method.
     *
     * @return void
     */
    public static function enableExtraDumpTypes(): void {
        $types = [
            Type::Warning,
            Type::Deprecated,
            Type::Todo,
            Type::Note,
            Type::Fix,
            Type::Hack,
        ];

        // Append only missing types.
        foreach($types as $type) {
            if (!in_array($type, self::$additionalTypes, true)) self::$additionalTypes[] = $type;
        }
    }

    /**
     * Private Dumper constructor
     */
    private function __construct() {
        // echo __METHOD__;
        if (!isset(self::$silences)) {
            self::$silences = new Options();
        }
    }

    /**
     * Get Dumper's instance
     *
     * register the shortcut `what`:
     *  ::dumper('what');
     *
     * using `what`:
     *  $what($something, 'Dumped using shortcut `what`');
     *
     * @param null|string $dumpAlias   [optional] register a global variable shortcut function with name $dumpAlias for `dump`. Shortcut must also be a valid variable/function name.
     *
     * @param null|string $assertAlias [optional] register a global variable shortcut function with name $assertAlias for `assert`. Shortcut must also be a valid variable/function name.
     *
     * @return Dumper
     */
    public static function dumper(?string $dumpAlias = null, ?string $assertAlias = null): self {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }

        if (!is_null($dumpAlias) && !isset($GLOBALS[$dumpAlias]) && preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $dumpAlias)) {
            $GLOBALS[$dumpAlias] = self::dump(...);
        }

        if (!is_null($assertAlias) && !isset($GLOBALS[$assertAlias]) && preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $assertAlias)) {
            $GLOBALS[$assertAlias] = self::assert(...);
        }

        return self::$instance;
    }

    /**
     * When destroyed, the dumps get written to the page
     */
    public function __destruct() {
        if (self::$enabled && count(self::$dumps) > 0) {
            ob_start();
            fwrite($this->out, $this->render());
            ob_flush();
        }
    }

    /**
     * With Args: Add a dump to the collection
     * OR
     * Without Args: Write current dumps to page
     *
     * @param mixed       $data item to dump
     * @param null|string $label
     * @param array       $options
     *
     * @return Dumper
     *
     * @throws RuntimeException
     * @throws ReflectionException
     * @throws JsonException|\ReflectionException
     */
    public function __invoke(mixed $data = null, ?string $label = null, array $options = []): self {
        return self::dump($data, $label, $options);
    }

    /**
     * Gets the current set of console colours
     *
     * options (and defaults with description):
     *  - reset => "\033[0m", # console default
     *  - dumper => "\033[35m", # magenta
     *  - label => "\033[36m", # cyan
     *  - file => "\033[97m", # white
     *  - line => "\033[31m", # red
     *  - divider => "\033[33m", # yellow
     *
     * @since 1.14.0
     *
     * @return array console colours
     */
    public static function getConsoleColours(): array {
        return self::$consoleColours;
    }

    /**
     * Set or disable custom colours for console output
     *
     * There are a few elements that can be set using console colour escape codes.
     *
     * options (and defaults with description):
     *  - reset => "\033[0m", # console default
     *  - dumper => "\033[35m", # magenta
     *  - label => "\033[36m", # cyan
     *  - file => "\033[97m", # white
     *  - line => "\033[31m", # red
     *  - divider => "\033[33m", # yellow
     *
     * @since 1.14.0
     *
     * @param false|array $colours `false` to disable, `[]` (empty array) for default, or set the colours using array keys provided.
     *
     * @return Dumper Dumper instance
     */
    public static function setConsoleColours(false|array $colours = []): self {
        if ($colours === false) {
            self::$consoleColours = [
                'reset'   => '',
                'dumper'  => '',
                'label'   => '',
                'file'    => '',
                'line'    => '',
                'divider' => '',
            ];
        } elseif (count($colours) === 0) {
            self::$consoleColours = [
                'reset'   => "\033[0m",
                # console default
                'dumper'  => "\033[35m",
                # magenta
                'label'   => "\033[36m",
                # cyan
                'file'    => "\033[97m",
                # white
                'line'    => "\033[31m",
                # red
                'divider' => "\033[33m",
                # yellow
            ];
        } else {
            self::$consoleColours = array_filter($colours, static fn($k) => array_key_exists($k, self::$consoleColours), ARRAY_FILTER_USE_KEY) + self::$consoleColours;
        }

        return self::dumper();
    }

    /**
     * Set Colours
     *
     * @since 1.14.0
     * @see   Dumper::setConsoleColours()    alias
     *
     * @param false|array $colors
     *
     * @return static
     */
    public static function setConsoleColors(false|array $colors = []): self {
        return self::setConsoleColours($colors);
    }

    /**
     * Prepare the string for writing to page
     *
     * @since 1.17.0 console divider line stretches to the end of the page
     *
     * @return string
     */
    protected function render(): string {
        // Check for command line
        if (self::isCli()) {
            $c = (object)self::$consoleColours;

            $divider = str_repeat('=', Shell::columns());
            $code = implode("$c->divider$divider$c->reset " . PHP_EOL, self::$dumps);
            self::$dumps = [];

            return "{$c->dumper}DUMPER$c->reset" . PHP_EOL . $code;
        }

        $code = implode(PHP_EOL, self::$dumps);
        self::$dumps = [];

        $style = file_get_contents(__DIR__ . '/../css/dumper.css');

        $open = self::$expanded ? ' open' : '';

        // @formatter:off
        return <<<DUMPER_HTML
<style id="inane-dumper-style">$style</style>
<div class="dumper">
<details class="dumper-window"$open>
    <summary class="dumper-title">dumper</summary>
    <div class="dumper-body">$code</div>
</details>
</div>
DUMPER_HTML;
        // @formatter:on
    }

    /**
     * Filters `debug_backtrace` for the information relevant to Dumper
     *
     * @since 1.9.1
     *
     * @return array Dumper required trace data
     */
    private static function getTrace(): array {
        $i = -1;
        $trace = debug_backtrace();

        foreach($trace as $t) {
            $i++;
            $file = array_key_exists('file', $t) ? str_replace('\\', '/', $t['file']) : 'none';
            $dir = dirname($file);
            if (!str_ends_with($dir, 'dumper/src') && !in_array(basename($file), [
                    'Dumper.php',
                    'bootstrap.php',
                ])) {
                break;
            }
        }

        return [
            $trace[$i],
            $trace[$i + 1] ?? null,
        ];
    }

    /**
     * Get method silence state
     *
     * @since 1.10.0
     *
     * @param Options $backtrace
     *
     * @return bool silence state
     *
     * @throws RuntimeException
     *
     */
    private static function getMethodSilence(Options $backtrace): bool {
        $class = self::$silences->get($backtrace->class)->object;
        $instance = null;

        if (self::$silences->get($backtrace->class)->methods->has($backtrace->function)) {
            $instance = self::$silences->get($backtrace->class)->methods->get($backtrace->function)->instance;
        } elseif ($backtrace->function && $class->hasMethod($backtrace->function)) {
            $attributes = $class->getMethod($backtrace->function)
                ->getAttributes(Silence::class)
            ;
            $instance = count($attributes) > 0 ? $attributes[0]->newInstance() : null;

            self::$silences->get($backtrace->class)->methods->set($backtrace->function, [
                'instance' => $instance,
            ]);
        }

        return $instance && $instance();
    }

    /**
     * Create a label for the dump with relevant information
     *
     * @since 1.13.0 Supports `Attribute::TARGET_FUNCTION`
     *
     * @param null|string $type     variable type
     * @param Type        $dumpType dump type, default: `Type::Dump`
     * @param null|string $label    label text
     *
     * @return null|string If Attribute Silence true return null
     *
     * @throws ReflectionException|\ReflectionException
     * @throws RuntimeException|JsonException
     */
    protected static function formatLabel(?string $label = null, ?string $type = null, Type $dumpType = Type::Dump): ?string {
        [
            $src,
            $obj,
        ] = self::getTrace();

        $data = new Options();
        $data->file = $src['file'] ?? '';
        $data->line = $src['line'] ?? '';

        if (!is_null($obj)) {
            $data->class = $obj['class'] ?? false;
            $data->function = $obj['function'] ?? '';
        } else {
            $data->class = false;
        }

        // checking classes/functions for Silence attribute
        $classInstance = null;
        if (($data->class && self::$silences->has($data->class)) || ($data->class === false && self::$silences->has($data->function))) {
            $classInstance = self::$silences->get($data->class === false ? $data->function : $data->class)->instance;
        } elseif ($data->class || ($data->class === false && is_string($data->function) && function_exists($data->function))) {
            if ($data->class === false) {
                $class = new ReflectionFunction($data->function);
            } else {
                $class = new ReflectionClass($data->class);
            }

            $attributes = $class->getAttributes(Silence::class);
            $classInstance = count($attributes) > 0 ? $attributes[0]->newInstance() : null;

            self::$silences->set($data->class === false ? $data->function : $data->class, [
                'object'   => $class,
                'instance' => $classInstance,
                'methods'  => [],
            ]);
        }

        // Check Silence Attribute value and return of silence is on
        if (($classInstance && is_callable($classInstance) && $classInstance()) || ($data->class && self::getMethodSilence($data))) {
            return null;
        }

        $label = isset($label) ? "$label [$type]" : $type;

        if (in_array($dumpType, [
            Type::Deprecated,
            Type::Exception,
            Type::Fix,
            Type::Hack,
            Type::Note,
            Type::Todo,
            Type::Warning,
        ], true)) {
            $txtLower = strtolower($dumpType->name);
            $txtUpper = strtoupper($dumpType->name);
        }

        // CHECK CONSOLE
        if (self::isCli()) {
            if (in_array($dumpType, [
                Type::Deprecated,
                Type::Exception,
                Type::Fix,
                Type::Hack,
                Type::Note,
                Type::Todo,
                Type::Warning,
            ], true)) {
                $label = "$txtUpper: $label";
            }
            $c = (object)self::$consoleColours;

            $title = isset($label) ? "$c->label $label:$c->reset " : '';
            $file = "$c->file$data->file$c->reset::$c->line$data->line$c->reset";
            $class = $data->class ? " => $c->divider$data->class::$data->function$c->reset" : '';
        } else {
            // HTML
            if (in_array($dumpType, [
                Type::Deprecated,
                Type::Exception,
                Type::Fix,
                Type::Hack,
                Type::Note,
                Type::Todo,
                Type::Warning,
            ], true)) {
                $label = "<span class=\"type-$txtLower\">$txtUpper:</span> $label";
            }
            $title = isset($label) ? "<strong class=\"dump-label\">$label</strong> " : '';
            $file = "$data->file::<strong>$data->line</strong>";
            $class = $data->class ? " => $data->class::<strong>$data->function</strong>" : '';
        }

        return "$title$file$class" . PHP_EOL;
    }

    /**
     * Return information on variable
     *
     * @since 1.5.0
     *
     * @param mixed $v variable to query
     *
     * @return array info
     */
    protected static function analyseVariable(mixed $v): array {
        $trace = self::getTrace()[0];

        if (array_key_exists('file', $trace) && $file = @file($trace['file'])) {
            $id = $trace['line'] - 1;
            $line = $file[$id];
            preg_match('/\((\\$(\w+))/', $line, $match);
        } else {
            $match = [];
        }

        if (count($match) === 0) {
            $match = [
                '',
                '',
            ];
        } elseif (count($match) === 3) {
            array_shift($match);
        }

        $result = array_combine([
            'variable',
            'name',
        ], $match);
        $result['type'] = gettype($v);

        return $result;
    }

    /**
     * Add a dump to the collection
     *
     * @since version bump fixed output when buffering disabled.
     *
     * @param mixed         $data item to dump
     * @param null|string   $label
     * @param array|Options $options
     *
     * @return void
     */
    protected function addDump(mixed $data, ?string $label = null, array|Options $options = []): void {
        // Parse the variable to string
        $code = ($options['useVarExport'] ?? self::$useVarExport) ? var_export($data, true) : ObjectParser::parse($data, $this->parseDepth);

        // CHECK CONSOLE
        if (self::isCli()) {
            $output = "$label$code" . PHP_EOL;
        } else {
            // HTML
            $highlight = $options['highlight'] ?? self::$highlight;
            $code = $highlight->render($code);

            $open = ($options['open'] ?? false) ? 'open' : '';

            $output = <<<DUMPER_HTML
<div class="dump">
<details class="dump-window"$open>
    <summary>$label</summary>
    $code
</details>
</div>
DUMPER_HTML;
        }

        $buffer = is_bool(self::$bufferOutput) ? self::$bufferOutput : !self::isCli();
        if ($buffer) {
            self::$dumps[] = $output;
        } elseif (self::$enabled) {
            $c = (object)self::$consoleColours;
            fwrite($this->out, "{$c->dumper}DUMPER$c->reset:$output" . PHP_EOL);
        }
    }

    /**
     * Conditionally adds a dump to the collection
     *
     * options:
     *  - (bool=false) open: true - creates dumps open (the main panel is not affected)
     *  - (bool=false) useVarExport: true - uses `var_export` instead of dumper to generate dump string
     *
     * Chaining: You only need to bracket your arguments for repeated dumps.
     * Dumper::dump('one')('two', 'Label')
     *
     * @since 1.10.0
     *
     * @param mixed         $data       item to dump
     * @param null|string   $label
     * @param array|Options $options
     *
     * @param bool          $expression true suppress dump, false dump $data
     *
     * @return Dumper
     *
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws JsonException|\ReflectionException
     */
    public static function assert(bool $expression, mixed $data = null, ?string $label = null, array|Options $options = []): self {
        if (!$expression) {
            return self::dump($data, $label, $options);
        }

        return self::dumper();
    }

    /**
     * Add a dump to the collection
     *
     * options:
     *  - (bool=false) open: true - creates dumps open (the main panel is not affected)
     *  - (bool=false) useVarExport: true - uses `var_export` instead of dumper to generate dump string
     *  - (Type=Dump) type: Dump - set a custom type for the dump
     *  - (int=ref) parseDepth: set the depth to which an object is parsed
     *
     * Chaining: You only need to bracket your arguments for repeated dumps.
     * Dumper::dump('one')('two', 'Label')
     *
     * @param mixed                          $data    item to dump
     * @param null|string                    $label   text table for the dump
     * @param array|Options|OptionsInterface $options customised options for the dump
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function dump(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        $originalDepth = null;

        try {
            $originalDepth = self::dumper()->parseDepth;

            $type = Type::Dump;
            $parseDepthExtra = 0;
            if ($data instanceof \Throwable) {
                $type = Type::Exception;
                $parseDepthExtra = 2;
            }

//            $type = $data instanceof \Throwable ? Type::Exception : Type::Dump;
            $params = new Options([
                'open'         => false,
                'useVarExport' => false,
                'type'         => $type,
                'parseDepth'   => $originalDepth + $parseDepthExtra,
            ]);
            $params->modify($options);
            $params->lock();

            self::dumper()->parseDepth = $params->parseDepth;

            if ($params->type === Type::Dump || in_array($params->type, self::$additionalTypes, true)) {
                $info = self::analyseVariable($data);
                if (is_null($label) && $info['variable'] !== '') {
                    $label = $info['variable'];
                }
                if (in_array($params->type, [
                    Type::Dump,
                    Type::Deprecated,
                    Type::Exception,
                    Type::Fix,
                    Type::Hack,
                    Type::Note,
                    Type::Todo,
                    Type::Warning,
                ], true)) {
                    $label = self::formatLabel($label, $info['type'], $params->type);
                }
                if (!is_null($label)) {
                    self::dumper()
                        ->addDump($data, $label, $params)
                    ;
                }
            }
        } catch (RuntimeException|ReflectionException $e) {
            self::dumper()
                ->addDump($e)
            ;
        } finally {
            if ($originalDepth !== null) {
                self::dumper()->parseDepth = $originalDepth;
            }
        }

        return self::dumper();
    }

    /**
     * Adds a `Type::Todo` dump to the collection.
     *
     * Only written to output if `Type::Todo` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Todo`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function todo(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Todo])->complete($options);

        return self::dump($data, $label, $options);
    }

    /**
     * Adds a `Type::Note` dump to the collection.
     *
     * Only written to output if `Type::Note` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Note`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function note(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Note])->complete($options);

        return self::dump($data, $label, $options);
    }

    /**
     * Adds a `Type::Hack` dump to the collection.
     *
     * Only written to output if `Type::Hack` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Hack`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function hack(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Hack])->complete($options);

        return self::dump($data, $label, $options);
    }

    /**
     * Adds a `Type::Fix` dump to the collection.
     *
     * Only written to output if `Type::Fix` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Fix`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function fix(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Fix])->complete($options);

        return self::dump($data, $label, $options);
    }

    /**
     * Adds a `Type::Warning` dump to the collection.
     *
     * Only written to output if `Type::Warning` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Warning`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function warning(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Warning])->complete($options);

        return self::dump($data, $label, $options);
    }

    /**
     * Adds a `Type::Deprecated` dump to the collection.
     *
     * Only written to output if `Type::Deprecated` is enabled in `Dumper::$additionalTypes`.
     *
     * @see Dumper::dump
     * @see Dumper::enableExtraDumpTypes
     *
     * @param mixed                          $data    Item to dump.
     * @param null|string                    $label   Label for the dump.
     * @param array|Options|OptionsInterface $options Dump options; `type` is always `Type::Deprecated`.
     *
     * @return Dumper
     *
     * @throws JsonException
     * @throws \ReflectionException
     */
    public static function deprecated(mixed $data = null, ?string $label = null, array|Options|OptionsInterface $options = []): self {
        // complete() only adds missing keys, so the type cannot be overridden.
        $options = new Options(['type' => Type::Deprecated])->complete($options);

        return self::dump($data, $label, $options);
    }
}
