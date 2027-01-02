<?php

declare(strict_types=1);

namespace PhpEpub\Test\Support;

use Closure;
use PhpEpub\Build\BookBuilder;
use PhpEpub\Build\BookOptions;
use PhpEpub\Converters\CalibreAdapter;
use PhpEpub\Converters\DompdfAdapter;
use PhpEpub\Converters\TCPDFAdapter;
use PhpEpub\EpubFile;
use PhpEpub\EpubReader;
use PhpEpub\Exception;
use PhpEpub\Kindle\KindleChecker;
use PhpEpub\Merge\Merger;
use PhpEpub\Split\Splitter;
use PhpEpub\Split\SplitPlan;
use PhpEpub\Util\FileSystemHelper;

/**
 * Everything in the library that makes temporary files, for TempDirectoryTest and its child process
 * (temp-directory-child.php).
 */
final class TempDirectoryScenarios
{
    /**
     * Each prepares its books in a work directory and returns the operation that needs temporary files.
     * Without the GD extension Dompdf cannot draw the book's transparent image, so its scenario is left out.
     *
     * @return array<string, Closure(string): (Closure(): mixed)>
     */
    public static function all(): array
    {
        $scenarios = [
            'open' => static function (string $work): Closure {
                $path = self::book()->buildEpub($work . '/open.epub');

                return static fn () => EpubFile::open($path)->close();
            },
            'open from a string' => static function (string $work): Closure {
                $data = self::bytes($work);

                return static fn () => EpubFile::openString($data)->close();
            },
            'save to a string' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return $book->saveToString(...);
            },
            'merge' => static function (string $work): Closure {
                $books = [MergeBook::open(self::book(), $work), MergeBook::open(self::book(), $work)];

                return static fn () => (new Merger())->merge($books, null, $work . '/merged.epub');
            },
            'split' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return static fn (): array => (new Splitter())->split($book, SplitPlan::everySpineItems(1), $work . '/parts');
            },
            'build' => static fn (string $work): Closure => static fn () => (new BookBuilder(new BookOptions(title: 'Built')))->fromMarkdown("# One\n\nText.\n"),
            'Kindle size check' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return static fn (): array => (new KindleChecker($book, null, 100, 50))->check();
            },
            'reader from a string' => static function (string $work): Closure {
                $data = self::bytes($work);

                return static fn () => EpubReader::fromString($data, null, null, true)->close();
            },
            'reader from a stream' => static function (string $work): Closure {
                $path = self::book()->buildEpub($work . '/stream.epub');

                return static function () use ($path): void {
                    $stream = fopen($path, 'rb') ?: throw new \RuntimeException('Cannot open the test book');
                    try {
                        EpubReader::openStream($stream)->close();
                    } finally {
                        fclose($stream);
                    }
                };
            },
            'PDF with Dompdf' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return static fn () => $book->convert(new DompdfAdapter(), $work . '/dompdf.pdf');
            },
            'PDF with TCPDF' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return static fn () => $book->convert(new TCPDFAdapter(), $work . '/tcpdf.pdf');
            },
            // PHP stands in for ebook-convert and refuses the arguments, after the book was packaged and the program run.
            'Calibre' => static function (string $work): Closure {
                $book = MergeBook::open(self::book(), $work);

                return static function () use ($book, $work): void {
                    try {
                        $book->convert(new CalibreAdapter(['calibre_path' => PHP_BINARY, 'timeout' => 30]), $work . '/calibre.mobi');
                    } catch (Exception $exception) {
                        // The stand-in produced nothing; any other failure counts.
                        $exception->getMessage() === 'Calibre conversion failed' || str_contains($exception->getMessage(), 'calibre_') || throw $exception;
                    }
                };
            },
            'run a program' => static fn (string $work): Closure => static fn (): array => (new FileSystemHelper())->runProcess([PHP_BINARY, '-r', 'echo 1;'], 30),
        ];

        if (! extension_loaded('gd')) {
            unset($scenarios['PDF with Dompdf']);
        }

        return $scenarios;
    }

    /**
     * Two chapters with an image that has transparency and an SVG, which the PDF libraries buffer in files.
     */
    private static function book(): EpubBuilder
    {
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="red"/></svg>');
        $body = '<h1>One</h1><p><img alt="" src="data:image/png;base64,' . EpubBuilder::PNG . '"/>'
            . '<img alt="" src="data:image/svg+xml;base64,' . $svg . '"/></p>';

        return MergeBook::builder('urn:uuid:3f1e2a4c-5b6d-4e7f-8a9b-0c1d2e3f4a5b', 'Book', chapterBodies: [1 => $body]);
    }

    private static function bytes(string $work): string
    {
        return (string) file_get_contents(self::book()->buildEpub($work . '/bytes.epub'));
    }
}
