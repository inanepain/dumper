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

namespace Inane\Dumper\Tests;

use Inane\Dumper\Dumper;
use Inane\Dumper\Silence;
use Inane\Dumper\Type;
use Inane\Stdlib\Exception\ReflectionException;
use Inane\Stdlib\Exception\RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException as PhpRuntimeException;

/**
 * Dumper test
 */
final class DumperTest extends TestCase {
    /**
     * Static Dumper state captured before each test
     */
    private array $state = [];

    /**
     * Buffers dumps so they can be inspected
     *
     * @return void
     */
    protected function setUp(): void {
        $this->state = [
            'enabled'         => Dumper::$enabled,
            'bufferOutput'    => Dumper::$bufferOutput,
            'useVarExport'    => Dumper::$useVarExport,
            'additionalTypes' => Dumper::$additionalTypes,
        ];

        Dumper::$enabled = true;
        Dumper::$bufferOutput = true;
        Dumper::$useVarExport = false;
        Dumper::$additionalTypes = [Type::Exception];
        $this->clearDumps();
    }

    /**
     * Discards buffered dumps and restores static state
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->clearDumps();

        foreach($this->state as $property => $value) Dumper::$$property = $value;
    }

    /**
     * Buffered dumps
     *
     * @return string[]
     */
    private function dumps(): array {
        return new ReflectionProperty(Dumper::class, 'dumps')->getValue();
    }

    /**
     * Empties the dump buffer
     *
     * @return void
     */
    private function clearDumps(): void {
        new ReflectionProperty(Dumper::class, 'dumps')->setValue(null, []);
    }

    /**
     * Typed shortcut methods and their types
     *
     * @return array<string, array{string, Type}>
     */
    public static function typedMethods(): array {
        return [
            'todo'       => ['todo', Type::Todo],
            'note'       => ['note', Type::Note],
            'fix'        => ['fix', Type::Fix],
            'hack'       => ['hack', Type::Hack],
            'warning'    => ['warning', Type::Warning],
            'deprecated' => ['deprecated', Type::Deprecated],
        ];
    }

    /**
     * Tests that typed dumps are only collected once their type is enabled
     *
     * @param string $method
     * @param Type   $type
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    #[DataProvider('typedMethods')]
    public function testTypedDumpsRequireTheirTypeToBeEnabled(string $method, Type $type): void {
        Dumper::$method('value', 'hidden');
        $this->assertSame([], $this->dumps());

        Dumper::$additionalTypes[] = $type;
        // The type option cannot be overridden.
        Dumper::$method('value', 'shown', ['type' => Type::Dump]);

        $this->assertCount(1, $this->dumps());
        $this->assertStringContainsString(strtoupper($type->name) . ': shown [string]', $this->dumps()[0]);
    }

    /**
     * Tests that the extra types are enabled once and Silence is left off
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testEnableExtraDumpTypesAddsEachTypeOnce(): void {
        Dumper::enableExtraDumpTypes();
        Dumper::enableExtraDumpTypes();

        $this->assertSame([
            Type::Exception,
            Type::Warning,
            Type::Deprecated,
            Type::Todo,
            Type::Note,
            Type::Fix,
            Type::Hack,
        ], Dumper::$additionalTypes);
    }

    /**
     * Tests that exceptions are typed and shown by default, but can be switched off
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testExceptionsAreDumpedAsTheExceptionType(): void {
        Dumper::dump(new PhpRuntimeException('boom'), 'failure');

        $this->assertCount(1, $this->dumps());
        $this->assertStringContainsString('EXCEPTION: failure [object]', $this->dumps()[0]);

        $this->clearDumps();
        Dumper::$additionalTypes = [];
        Dumper::dump(new PhpRuntimeException('boom'));

        $this->assertSame([], $this->dumps());
    }

    /**
     * The extra depth for a Throwable applies to that dump only
     *
     * @return void
     *
     * @throws ExpectationFailedException
     * @throws \JsonException
     * @throws \ReflectionException
     */
    public function testThrowableDumpsRestoreTheParseDepth(): void {
        $depth = Dumper::dumper()->parseDepth;

        Dumper::dump(new PhpRuntimeException('first'));
        Dumper::dump(new \Error('second'));

        $this->assertSame($depth, Dumper::dumper()->parseDepth);
    }

    /**
     * Tests that assert only dumps when the expression is false
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testAssertDumpsOnlyWhenTheExpressionFails(): void {
        da(true, 'value', 'passed');
        $this->assertSame([], $this->dumps());

        da(false, 'value', 'failed');
        $this->assertCount(1, $this->dumps());
        $this->assertStringContainsString('failed [string]', $this->dumps()[0]);
    }

    /**
     * Tests that a method level Silence attribute suppresses its dumps
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testSilencedMethodWritesNothing(): void {
        $this->dumpSilently();

        $this->assertSame([], $this->dumps());
    }

    /**
     * Dumps from a silenced method
     *
     * @return void
     */
    #[Silence]
    private function dumpSilently(): void {
        dd('value', 'silenced');
    }

    /**
     * Tests that a dump made inside a closure in a class is collected
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testDumpInsideAClassClosureIsCollected(): void {
        (fn() => Dumper::dump('value', 'closure'))();

        $this->assertCount(1, $this->dumps());
        $this->assertStringContainsString('closure [string]', $this->dumps()[0]);
    }

    /**
     * Tests that global variable aliases are registered for dump and assert
     *
     * @return void
     *
     * @throws ExpectationFailedException
     */
    public function testDumperRegistersVariableAliases(): void {
        try {
            Dumper::dumper('testDumpAlias', 'testAssertAlias');

            $GLOBALS['testDumpAlias']('value', 'aliased');
            $GLOBALS['testAssertAlias'](false, 'value', 'asserted');

            $this->assertCount(2, $this->dumps());
        } finally {
            unset($GLOBALS['testDumpAlias'], $GLOBALS['testAssertAlias']);
        }
    }

    /**
     * Tests that console colours can be partially overridden and switched off entirely
     *
     * @return void
     *
     * @throws ReflectionException
     * @throws RuntimeException
     */
    public function testConsoleColoursCanBeCustomisedAndDisabled(): void {
        // Dumper state is static, so capture it for restoration.
        $originalColours = Dumper::getConsoleColours();

        try {
            // A partial colour set is merged, leaving untouched keys as they were.
            $this->assertInstanceOf(Dumper::class, Dumper::setConsoleColours(['label' => 'custom']));
            $this->assertSame('custom', Dumper::getConsoleColours()['label']);
            $this->assertSame($originalColours['reset'], Dumper::getConsoleColours()['reset']);

            // Disabling colours blanks every entry.
            Dumper::setConsoleColors(false);

            $this->assertSame([
                'reset'   => '',
                'dumper'  => '',
                'label'   => '',
                'file'    => '',
                'line'    => '',
                'divider' => '',
            ], Dumper::getConsoleColours());
        } finally {
            // Always hand the shared static state back untouched.
            Dumper::setConsoleColours($originalColours);
        }
    }
}
