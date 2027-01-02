<?php

declare(strict_types=1);

// Run by TempDirectoryTest in a process whose system temporary directory is private to the test
// (-d sys_temp_dir=...), so that every write to it can be seen: also of a file that is deleted again.

use PhpEpub\EpubFile;
use PhpEpub\Test\Support\TempDirectoryScenarios;
use PhpEpub\Util\FileSystemHelper;
use PhpEpub\Util\TempDirectory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $mode, $work, $directory] = $arguments;

if ($mode === 'fatal') {
    TempDirectory::set($directory);
    register_shutdown_function(static fn (): bool => (new FileSystemHelper())->deleteDirectory($directory));
    $book = EpubFile::open($work . '/book.epub');
    echo count(scandir($directory) ?: []) - 2, "\n";
    ini_set('memory_limit', '64M');
    $length = strlen(str_repeat('x', 256 * 1024 * 1024));
    echo 'not reached: ', $length;
    exit(0);
}

$system = sys_get_temp_dir();
$result = [];
foreach (TempDirectoryScenarios::all() as $name => $prepare) {
    $scenarioWork = $work . '/' . count($result);
    mkdir($scenarioWork . '/prepared', 0777, true);
    TempDirectory::set($scenarioWork . '/prepared');
    $operation = $prepare($scenarioWork);

    TempDirectory::set($mode === 'custom' ? $directory : null);
    gc_collect_cycles();
    // Creating or deleting an entry changes the modification time of a directory.
    touch($system, 1_000_000_000);
    $operation();
    clearstatcache();
    $result[$name] = filemtime($system) !== 1_000_000_000 || count(scandir($system) ?: []) > 2;
}

echo json_encode($result, JSON_THROW_ON_ERROR);
