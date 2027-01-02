<?php

declare(strict_types=1);

namespace PhpEpub\Test\Util;

use Closure;
use PhpEpub\Exception;
use PhpEpub\Test\Support\EpubBuilder;
use PhpEpub\Test\Support\TempDirectoryScenarios;
use PhpEpub\Util\FileSystemHelper;
use PhpEpub\Util\TempDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TempDirectoryTest extends TestCase
{
    private string $workDir;

    private string $custom;

    protected function setUp(): void
    {
        $workDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'temp_directory_' . bin2hex(random_bytes(8));
        mkdir($workDir . DIRECTORY_SEPARATOR . 'custom', 0777, true);
        mkdir($workDir . DIRECTORY_SEPARATOR . 'prepared');
        mkdir($workDir . DIRECTORY_SEPARATOR . 'system');
        $this->workDir = (string) realpath($workDir);
        $this->custom = $this->workDir . DIRECTORY_SEPARATOR . 'custom';
    }

    protected function tearDown(): void
    {
        TempDirectory::set(null);
        (new FileSystemHelper())->deleteDirectory($this->workDir);
    }

    public function testTheSystemDirectoryIsTheDefault(): void
    {
        $this->assertSame(sys_get_temp_dir(), TempDirectory::get());

        TempDirectory::set($this->custom);
        $this->assertSame($this->custom, TempDirectory::get());

        TempDirectory::set(null);
        $this->assertSame(sys_get_temp_dir(), TempDirectory::get());
    }

    public function testARelativePathIsMadeAbsolute(): void
    {
        $previous = (string) getcwd();
        chdir($this->workDir);

        try {
            TempDirectory::set('custom');
        } finally {
            chdir($previous);
        }

        $this->assertSame($this->custom, TempDirectory::get());
    }

    public function testAnUnusableDirectoryIsRefusedAndTheSettingKept(): void
    {
        TempDirectory::set($this->custom);
        file_put_contents($this->workDir . '/file', '');

        foreach (['', $this->workDir . '/missing', $this->workDir . '/file', $this->custom . "\0"] as $path) {
            try {
                TempDirectory::set($path);
                $this->fail("Expected \"{$path}\" to be refused.");
            } catch (Exception $exception) {
                $this->assertStringContainsString('must be an existing, writable directory', $exception->getMessage());
            }
        }

        $this->assertSame($this->custom, TempDirectory::get());
    }

    public function testADirectoryThatIsNotWritableIsRefused(): void
    {
        chmod($this->custom, 0500);

        try {
            if (is_writable($this->custom)) {
                $this->markTestSkipped('Read-only directories are writable here (Windows, or running as root).');
            }

            $this->expectException(Exception::class);
            TempDirectory::set($this->custom);
        } finally {
            chmod($this->custom, 0700);
        }
    }

    public function testCreateFileMakesAPrivateFile(): void
    {
        TempDirectory::set($this->custom);

        $path = TempDirectory::createFile('prefix-');

        $this->assertSame($this->custom, dirname($path));
        $this->assertMatchesRegularExpression('/^prefix-[0-9a-f]{32}$/', basename($path));
        $this->assertSame(0, filesize($path));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0600, fileperms($path) & 0777);
        }
    }

    public function testProgramsGetTheDirectoryAndTheRestOfTheEnvironment(): void
    {
        $code = 'echo json_encode([getenv("TMPDIR"), getenv("TEMP"), getenv("TMP"), getenv("CALIBRE_TEMP_DIR"), getenv("PHP_EPUB_TEST")]);';
        putenv('PHP_EPUB_TEST=kept');

        try {
            TempDirectory::set($this->custom);
            $result = (new FileSystemHelper())->runProcess([PHP_BINARY, '-r', $code], 30);
        } finally {
            putenv('PHP_EPUB_TEST');
        }

        $this->assertSame([$this->custom, $this->custom, $this->custom, $this->custom, 'kept'], json_decode($result['output'], true));

        TempDirectory::set(null);
        $this->assertNull(TempDirectory::processEnvironment());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scenarios(): iterable
    {
        foreach (array_keys(TempDirectoryScenarios::all()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('scenarios')]
    public function testTheDirectoryIsUsedAndLeftEmpty(string $name): void
    {
        $operation = $this->prepare($name);
        // Creating or deleting an entry changes the modification time of a directory.
        touch($this->custom, 1_000_000_000);

        $operation();

        // Dompdf deletes its image files when its objects, which refer to each other, are collected.
        gc_collect_cycles();
        clearstatcache();
        $this->assertNotSame(1_000_000_000, filemtime($this->custom));
        $this->assertSame(['.', '..'], scandir($this->custom));
    }

    #[DataProvider('scenarios')]
    public function testADirectoryDeletedLaterIsAnErrorAndNotRecreated(string $name): void
    {
        $operation = $this->prepare($name);
        rmdir($this->custom);

        try {
            $operation();
            $this->fail('Expected an exception.');
        } catch (Exception $exception) {
            $this->assertStringContainsString($this->custom, $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->custom);
    }

    public function testNothingIsWrittenToTheSystemDirectory(): void
    {
        $names = array_keys(TempDirectoryScenarios::all());

        $this->assertSame(array_fill_keys($names, false), json_decode($this->child('custom'), true));
        $this->assertSame(['.', '..'], scandir($this->custom));
    }

    /**
     * The control for the test above: without the setting every scenario does write to the system directory.
     */
    public function testTheSystemDirectoryIsUsedWithoutASetting(): void
    {
        $names = array_keys(TempDirectoryScenarios::all());

        $this->assertSame(array_fill_keys($names, true), json_decode($this->child('default'), true));
        $this->assertSame(['.', '..'], scandir($this->workDir . '/system'));
    }

    public function testAShutdownFunctionCanCleanUpAfterAFatalError(): void
    {
        EpubBuilder::epub3()->buildEpub($this->workDir . '/book.epub');

        $output = $this->child('fatal', 255);

        $this->assertStringStartsWith('1', $output);
        $this->assertStringContainsString('Allowed memory size', $output);
        $this->assertStringNotContainsString('not reached', $output);
        $this->assertDirectoryDoesNotExist($this->custom);
        $this->assertSame(['.', '..'], scandir($this->workDir . '/system'));
    }

    /**
     * Prepares the scenario's books in another directory, then sets the custom one.
     *
     * @return Closure(): mixed
     */
    private function prepare(string $name): Closure
    {
        TempDirectory::set($this->workDir . '/prepared');
        $operation = TempDirectoryScenarios::all()[$name]($this->workDir);
        TempDirectory::set($this->custom);

        return $operation;
    }

    private function child(string $mode, int $exitCode = 0): string
    {
        $result = (new FileSystemHelper())->runProcess([
            PHP_BINARY,
            '-d', 'sys_temp_dir=' . $this->workDir . DIRECTORY_SEPARATOR . 'system',
            '-d', 'memory_limit=512M',
            '-d', 'display_errors=1',
            dirname(__DIR__) . '/Support/temp-directory-child.php',
            $mode,
            $this->workDir,
            $this->custom,
        ], 120);
        $this->assertSame($exitCode, $result['exitCode'], $result['output']);

        return $result['output'];
    }
}
