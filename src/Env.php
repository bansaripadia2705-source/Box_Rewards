<?php
declare(strict_types=1);

final class Env
{
    private static array $vars = [];

    public static function load(string $file): void
    {
        if (is_file($file)) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $idx => $line) {
                    if ($idx === 0) $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                    [$k, $v] = explode('=', $line, 2);
                    $v = trim($v);
                    if (strlen($v) >= 2 && (($v[0] === '"' && $v[-1] === '"') || ($v[0] === "'" && $v[-1] === "'"))) {
                        $v = substr($v, 1, -1);
                    }
                    self::$vars[trim($k)] = $v;
                }
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        if ($v !== false && $v !== '') return $v;
        return self::$vars[$key] ?? $default;
    }
}
