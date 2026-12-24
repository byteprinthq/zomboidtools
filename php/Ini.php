<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

/** The server's ini file. Only the value of a line that is changed is touched; every other byte stays. */
final class Ini
{
    public static function get(string $text, string $key): ?string
    {
        return preg_match('/^(?:\xEF\xBB\xBF)?[ \t]*'.preg_quote($key, '/').'[ \t]*=([^\r\n]*)/m', $text, $found) === 1 ? $found[1] : null;
    }

    public static function set(string $text, string $key, string $value): string
    {
        throw_if(preg_match('/[\r\n\x00]/', $value) === 1, new Refused('value', 422));
        $line = '/^((?:\xEF\xBB\xBF)?[ \t]*'.preg_quote($key, '/').'[ \t]*=)[^\r\n]*/m';
        if (preg_match($line, $text) === 1) {
            return (string) preg_replace_callback($line, fn (array $part): string => $part[1].$value, $text, 1);
        }
        $end = str_contains($text, "\r\n") ? "\r\n" : "\n";

        return $text.($text === '' || str_ends_with($text, "\n") ? '' : $end)."$key=$value$end";
    }

    /** @return list<string> "a;b;;c" as ["a", "b", "c"] */
    public static function list(?string $value): array
    {
        return array_values(array_filter(array_map(trim(...), explode(';', $value ?? '')), fn (string $one): bool => $one !== ''));
    }
}
