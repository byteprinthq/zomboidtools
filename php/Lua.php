<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

/**
 * Reads SandboxVars.lua as data and never runs it. Only tables, names, numbers, words in quotes, true and false are understood;
 * anything else makes the whole file unreadable for this page. A change replaces the bytes of one value and nothing more.
 */
final class Lua
{
    private const int DEEPEST = 6;

    /** @var list<array{0: string, 1: string, 2: int, 3: list<string>}> kind, text, offset, the comments before it */
    private array $tokens = [];

    private int $at = 0;

    /** @var array<string, array{path: string, key: string, group: string, type: string, value: mixed, from: int, length: int, notes: list<string>}> */
    private array $found = [];

    /** @return array<string, array{path: string, key: string, group: string, type: string, value: mixed, from: int, length: int, notes: list<string>}>|null null: not understood */
    public static function read(string $text): ?array
    {
        $lua = new self;
        try {
            if (strlen($text) > 500_000 || ! $lua->split($text)) {
                return null;
            }
            $lua->take('name');
            $lua->take('=');
            $lua->table('', 0);

            return $lua->at === count($lua->tokens) ? $lua->found : null;
        } catch (\UnderflowException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $values path => new value
     */
    public static function write(string $text, array $values): string
    {
        $all = self::read($text) ?? throw new Refused('unreadable');
        $changes = [];
        foreach ($values as $path => $value) {
            $one = $all[$path] ?? throw new Refused('unknown', 422, ['name' => (string) $path]);
            $changes[$one['from']] = [$one['length'], self::literal($one, $value)];
        }
        krsort($changes);
        foreach ($changes as $from => [$length, $new]) {
            $text = substr_replace($text, $new, $from, $length);
        }

        return $text;
    }

    /** @param array{path: string, type: string, value: mixed} $one */
    private static function literal(array $one, mixed $value): string
    {
        $wrong = new Refused('value', 422, ['name' => $one['path']]);
        switch ($one['type']) {
            case 'bool':
                return is_bool($value) ? ($value ? 'true' : 'false') : throw $wrong;
            case 'int':
            case 'float':
                throw_unless((is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 1e12, $wrong);
                // A whole number stays whole where the file had one; a decimal keeps its point, as the game writes it.
                if ($one['type'] === 'int' && floor((float) $value) === (float) $value) {
                    return (string) (int) $value;
                }
                $written = rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');

                return str_contains($written, '.') ? $written : "$written.0";
            default:
                throw_unless(is_string($value) && strlen($value) <= 4000 && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1, $wrong);

                return '"'.addcslashes($value, '"\\').'"';
        }
    }

    private function split(string $text): bool
    {
        $at = str_starts_with($text, "\xEF\xBB\xBF") ? 3 : 0;
        $end = strlen($text);
        $notes = [];
        while ($at < $end) {
            if (preg_match('/\G\s+/', $text, $part, 0, $at)) {
                $at += strlen($part[0]);
            } elseif (preg_match('/\G--\[(=*)\[.*?\]\1\]/s', $text, $part, 0, $at)) {
                $at += strlen($part[0]);
            } elseif (preg_match('/\G--([^\n]*)/', $text, $part, 0, $at)) {
                $notes[] = trim($part[1]);
                $at += strlen($part[0]);
            } elseif (preg_match('/\G(?:"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\')/s', $text, $part, 0, $at)) {
                $this->tokens[] = ['string', $part[0], $at, $notes];
                $notes = [];
                $at += strlen($part[0]);
            } elseif (preg_match('/\G(?:-?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?)/', $text, $part, 0, $at)) {
                $this->tokens[] = ['number', $part[0], $at, $notes];
                $notes = [];
                $at += strlen($part[0]);
            } elseif (preg_match('/\G[A-Za-z_]\w*/', $text, $part, 0, $at)) {
                $this->tokens[] = [in_array($part[0], ['true', 'false'], true) ? 'bool' : 'name', $part[0], $at, $notes];
                $notes = [];
                $at += strlen($part[0]);
            } elseif (str_contains('{}=,;[]', $text[$at])) {
                $this->tokens[] = [$text[$at], $text[$at], $at, $notes];
                $notes = [];
                $at++;
            } else {
                return false;
            }
            if (count($this->tokens) > 30_000) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: string, 1: string, 2: int, 3: list<string>} */
    private function take(string ...$kinds): array
    {
        $token = $this->tokens[$this->at] ?? throw new \UnderflowException;
        if (! in_array($token[0], $kinds, true)) {
            throw new \UnderflowException;
        }
        $this->at++;

        return $token;
    }

    private function peek(int $ahead = 0): string
    {
        return $this->tokens[$this->at + $ahead][0] ?? '';
    }

    private function table(string $group, int $depth): void
    {
        if ($depth > self::DEEPEST) {
            throw new \UnderflowException;
        }
        $this->take('{');
        while ($this->peek() !== '}') {
            if ($this->peek() === '[') {
                $first = $this->take('[');
                $key = trim($this->take('string', 'number')[1], '"\'');
                $this->take(']');
                $this->take('=');
            } elseif ($this->peek() === 'name' && $this->peek(1) === '=') {
                $first = $this->take('name');
                $key = $first[1];
                $this->take('=');
            } else {
                // A plain list of values: kept as it is, not offered as a setting.
                $first = null;
                $key = null;
            }
            if ($this->peek() === '{') {
                $this->table($key === null ? "$group.*" : ltrim("$group.$key", '.'), $depth + 1);
            } else {
                $value = $this->take('string', 'number', 'bool', 'name');
                if ($value[0] === 'name' && $value[1] !== 'nil') {
                    throw new \UnderflowException;
                }
                if ($key !== null && $value[0] !== 'name' && ! str_contains($group, '*') && ! str_contains($key, '.')) {
                    $path = ltrim("$group.$key", '.');
                    $type = match ($value[0]) {
                        'bool' => 'bool',
                        'string' => 'string',
                        default => preg_match('/^-?\d+$/', $value[1]) === 1 ? 'int' : 'float',
                    };
                    $this->found[$path] = ['path' => $path, 'key' => $key, 'group' => $group, 'type' => $type, 'value' => match ($type) {
                        'bool' => $value[1] === 'true',
                        'int' => (int) $value[1],
                        'float' => (float) $value[1],
                        default => mb_scrub(stripcslashes(substr($value[1], 1, -1))),
                    }, 'from' => $value[2], 'length' => strlen($value[1]), 'notes' => $first[3] ?? []];
                }
            }
            if ($this->peek() === ',' || $this->peek() === ';') {
                $this->take(',', ';');
            } elseif ($this->peek() !== '}') {
                throw new \UnderflowException;
            }
        }
        $this->take('}');
    }

    /**
     * What the game wrote above a setting: what it is, the choices of a numbered one, and the limits.
     *
     * @param  list<string>  $notes
     * @return array{help: string, options: list<array{value: int, label: string}>, min: ?float, max: ?float, default: ?string}
     */
    public static function about(array $notes): array
    {
        $help = [];
        $options = [];
        $min = $max = $default = null;
        foreach ($notes as $line) {
            $line = mb_scrub($line);
            if (preg_match('/^(-?\d+)\s*=\s*(.+)$/u', $line, $part) === 1) {
                $options[] = ['value' => (int) $part[1], 'label' => trim($part[2])];

                continue;
            }
            foreach (['min' => 'Min(?:imum)?', 'max' => 'Max(?:imum)?'] as $which => $word) {
                if (preg_match('/\b'.$word.'\s*[=:]\s*(-?\d+(?:\.\d+)?)/', $line, $part) === 1) {
                    $$which = (float) $part[1];
                }
            }
            if (preg_match('/\bDefault\s*[=:]\s*(.+?)\s*$/u', $line, $part) === 1) {
                $default = $part[1];
            }
            $text = trim((string) preg_replace('/\b(?:Min(?:imum)?|Max(?:imum)?)\s*[=:]\s*-?\d+(?:\.\d+)?|\bDefault\s*[=:].*$/u', '', $line));
            if ($text !== '') {
                $help[] = $text;
            }
        }

        return ['help' => mb_substr(implode(' ', $help), 0, 500), 'options' => $options, 'min' => $min, 'max' => $max, 'default' => $default];
    }
}
