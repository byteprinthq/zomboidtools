<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use PDO;
use RuntimeException;
use Throwable;

/** The database of accounts and bans, read from a copy. Passwords are never asked for. */
final class Accounts
{
    private const int MOST = 20_000_000;

    /** Build 42 names a level by a number. */
    private const array ROLES = [1 => 'banned', 2 => 'none', 3 => 'priority', 4 => 'observer', 5 => 'gm', 6 => 'moderator', 7 => 'admin'];

    /** @return array{found: bool, accounts: list<array<string, string>>, bans: list<array<string, string>>} */
    public function read(ServerFiles $files, string $path): array
    {
        $size = $files->in(dirname($path))[basename($path)]['size'] ?? null;
        if ($size === null) {
            return ['found' => false, 'accounts' => [], 'bans' => []];
        }
        throw_if($size > self::MOST, new Refused('too_big'));
        $bytes = $files->text($path, self::MOST) ?? throw new Refused('no_accounts', 404);
        $copy = (string) tempnam(sys_get_temp_dir(), 'zmbtl');
        try {
            file_put_contents($copy, $bytes);

            return ['found' => true] + self::open($copy);
        } catch (Throwable $problem) {
            logger()->warning('zomboidtools: the account database cannot be read', ['problem' => $problem->getMessage()]);
            throw new Refused('accounts_unreadable');
        } finally {
            @unlink($copy);
        }
    }

    /** @return array{accounts: list<array<string, string>>, bans: list<array<string, string>>} */
    public static function open(string $path): array
    {
        $db = new PDO("sqlite:$path", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        // The file comes from the server, so anyone who may write there chose what is in it. Only plain tables are asked: a view or
        // a virtual table of that name could keep a worker busy for ever.
        $db->exec('PRAGMA trusted_schema = OFF');
        $schema = [];
        foreach ($db->query('SELECT name, type, sql FROM sqlite_master')->fetchAll(PDO::FETCH_ASSOC) as $entry) {
            $schema[strtolower((string) $entry['name'])] = $entry;
        }
        $until = microtime(true) + 3;
        $rows = function (string $table, array $wanted) use ($db, $schema, $until): array {
            if (! isset($schema[$table])) {
                return [];
            }
            if ($schema[$table]['type'] !== 'table' || preg_match('/^\s*CREATE\s+VIRTUAL/i', (string) $schema[$table]['sql']) === 1) {
                throw new RuntimeException("$table is not a plain table");
            }
            // Versions of the game differ in their columns, so only those that are there are asked for. Computed columns are not.
            $there = array_column(array_filter($db->query("PRAGMA table_xinfo($table)")->fetchAll(PDO::FETCH_ASSOC), fn (array $column): bool => (int) $column['hidden'] === 0), 'name');
            $columns = array_map(fn (string $column): string => "substr($column, 1, 200) AS $column", array_values(array_intersect($wanted, $there)));
            if ($columns === []) {
                return [];
            }
            $query = $db->query('SELECT '.implode(', ', $columns)." FROM $table LIMIT 2000");
            $all = [];
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $all[] = $row;
                if (microtime(true) > $until) {
                    throw new RuntimeException('reading takes too long');
                }
            }

            return $all;
        };
        $text = fn (mixed $value): string => mb_substr(mb_scrub((string) $value), 0, 120);
        $accounts = $bans = [];
        foreach ($rows('whitelist', ['username', 'accesslevel', 'role', 'steamid', 'banned', 'lastConnection']) as $row) {
            $level = isset($row['role']) ? (self::ROLES[(int) $row['role']] ?? (string) $row['role']) : strtolower((string) ($row['accesslevel'] ?? ''));
            $banned = $level === 'banned' || in_array((string) ($row['banned'] ?? ''), ['1', 'true'], true);
            $accounts[] = ['name' => $text($row['username'] ?? ''), 'level' => $level === '' || $level === 'banned' ? 'none' : $text($level),
                'steamid' => $text($row['steamid'] ?? ''), 'last' => $text($row['lastConnection'] ?? ''), 'banned' => $banned ? '1' : ''];
            $banned && $bans[] = ['kind' => 'name', 'name' => $text($row['username'] ?? ''), 'reason' => ''];
        }
        foreach ($rows('bannedid', ['steamid', 'reason']) as $row) {
            $bans[] = ['kind' => 'steamid', 'name' => $text($row['steamid'] ?? ''), 'reason' => $text($row['reason'] ?? '')];
        }
        foreach ($rows('bannedip', ['ip', 'username', 'reason']) as $row) {
            // The address itself stays on the server: the name of who had it is enough to lift the ban.
            $bans[] = ['kind' => 'ip', 'name' => $text($row['username'] ?? ''), 'reason' => $text($row['reason'] ?? '')];
        }

        return ['accounts' => $accounts, 'bans' => $bans];
    }
}
