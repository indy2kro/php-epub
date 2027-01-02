<?php

declare(strict_types=1);

namespace PhpEpub\Util;

use PhpEpub\Exception;

/**
 * The directory the library makes its temporary files and directories in: the system's, unless set() names another.
 *
 * The setting is process-wide, so it also reaches the books that Merger, Splitter and the converters open themselves.
 * The library deletes what it makes, but a PHP fatal error (the time or memory limit) skips every finally block and
 * destructor: an application that sets a private directory per request can delete it in a shutdown function.
 */
final class TempDirectory
{
    /**
     * The variables that programs (Calibre among them) take their temporary directory from.
     */
    private const array ENVIRONMENT_VARIABLES = ['TMPDIR', 'TEMP', 'TMP', 'CALIBRE_TEMP_DIR'];

    private static ?string $directory = null;

    /**
     * Sets the directory for everything the library creates from now on; books that are open stay where they are.
     *
     * @param string|null $directory An existing, writable directory; null goes back to the system's.
     *
     * @throws Exception If it is not an existing, writable directory. The previous setting is then kept.
     */
    public static function set(?string $directory): void
    {
        if ($directory === null) {
            self::$directory = null;

            return;
        }

        // Absolute, because the working directory can change, and in shutdown functions it does on some servers.
        $path = ! str_contains($directory, "\0") && @is_dir($directory) && @is_writable($directory) ? realpath($directory) : false;
        $path !== false || throw new Exception("The temporary directory must be an existing, writable directory: {$directory}");

        self::$directory = $path;
    }

    /**
     * The directory in use. One that was set is returned even when it has been deleted since: creating something in it
     * then fails, and nothing is written elsewhere instead.
     */
    public static function get(): string
    {
        return self::$directory ?? sys_get_temp_dir();
    }

    /**
     * Creates an empty file with an unpredictable name that only the owner can read. Not with tempnam(), which
     * silently falls back to the system's directory when it cannot use the given one.
     *
     * @internal
     *
     * @throws Exception If the file cannot be created.
     */
    public static function createFile(string $prefix): string
    {
        $path = self::get() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(16));
        $file = @fopen($path, 'xb') ?: throw new Exception("Failed to create temporary file: {$path}");
        fclose($file);
        @chmod($path, 0600);

        return $path;
    }

    /**
     * The environment for a program the library starts, so that its temporary files go to the directory that was set;
     * null (inherit the environment) when none was.
     *
     * @internal
     *
     * @return array<string, string>|null
     */
    public static function processEnvironment(): ?array
    {
        if (self::$directory === null) {
            return null;
        }

        $environment = [];
        foreach (array_map(strval(...), array_keys(getenv())) as $name) {
            // Under FPM and CGI getenv() also lists the request (HTTP_PROXY is the client's "Proxy" header), which an
            // inherited environment does not have: take only what is set in the real one.
            $value = getenv($name, true);
            // Names are case-insensitive on Windows, where "Temp" would compete with "TEMP".
            if ($value !== false && ! in_array(strtoupper($name), self::ENVIRONMENT_VARIABLES, true)) {
                $environment[$name] = $value;
            }
        }

        return [...$environment, ...array_fill_keys(self::ENVIRONMENT_VARIABLES, self::$directory)];
    }
}
