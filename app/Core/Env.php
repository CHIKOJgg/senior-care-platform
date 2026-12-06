<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Minimal .env loader for direct PHP runs.
 *
 * Docker Compose already injects environment variables, so this loader never
 * overrides values that are already present. It makes `php -S ... router.php`
 * behave the same way as `docker compose up`: copy `.env.example` to `.env`
 * and the application sees the same configuration.
 */
final class Env
{
    private static bool $loaded = false;

    public static function load(?string $rootDir = null): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $root = $rootDir ?? dirname(__DIR__, 2);
        $environment = getenv('APP_ENV') ?: 'local';

        // Earlier files win because loadFile() never overwrites an existing value.
        // `.env.local` is loaded first in development so it can override `.env`.
        // Production only reads `.env.prod`, so a stray development `.env` can
        // never weaken production defaults.
        $files = $environment === 'production'
            ? [$root . '/.env.prod']
            : [$root . '/.env.local', $root . '/.env'];

        // If only a production env file exists, use it even without APP_ENV.
        if ($environment !== 'production' && !is_file($root . '/.env') && is_file($root . '/.env.prod')) {
            $files[] = $root . '/.env.prod';
        }

        foreach ($files as $file) {
            if (is_file($file) && is_readable($file)) {
                self::loadFile($file);
            }
        }
    }

    private static function loadFile(string $file): void
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = ltrim(substr($line, 7));
            }

            $separator = strpos($line, '=');
            if ($separator === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            // Real environment variables and earlier files take precedence.
            if (getenv($key) !== false) {
                continue;
            }

            $value = self::parseValue(substr($line, $separator + 1));
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private static function parseValue(string $raw): string
    {
        $value = trim($raw);
        if ($value === '') {
            return '';
        }

        $quote = $value[0];
        if ($quote === '"' || $quote === "'") {
            $end = strrpos($value, $quote);
            if ($end !== false && $end > 0) {
                $inner = substr($value, 1, $end - 1);
                if ($quote === '"') {
                    $inner = str_replace(
                        ['\\n', '\\r', '\\t', '\\"', '\\\\'],
                        ["\n", "\r", "\t", '"', '\\'],
                        $inner
                    );
                }
                return $inner;
            }
        }

        // Strip an inline comment only when it is separated by whitespace.
        $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
        return trim($value);
    }
}
