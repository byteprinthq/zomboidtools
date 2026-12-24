<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Throwable;

/**
 * Resetting parts of the world. Nothing is deleted: what goes is moved into a folder of ours and can be moved back, both only while
 * the server is off. A safety copy holds the files at the same paths they had, so what is in it is read from the copy itself; its
 * note only says when it was made and of which parts.
 */
final class World
{
    /** What belongs to each part, as names at the top of the folder of the save. */
    public const array PARTS = [
        'zombies' => '/^(zpop|apop)(_virtual)?$|^zpop_.*\.bin$/',
        'map' => '/^(map|chunkdata|isoregiondata|metagrid)$|^map_-?\d+_-?\d+\.bin$|^chunkdata_.*\.bin$/',
        'vehicles' => '/^vehicles\.db(-journal)?$/',
        'characters' => '/^players\.db(-journal)?$/',
    ];

    /** How many are moved with one request to the node. */
    public const int AT_ONCE = 500;

    private const string COPIES = ServerFiles::OURS.'/worlds';

    public function __construct(private readonly ServerFiles $files, private readonly Place $place) {}

    public static function id(): string
    {
        return gmdate('Ymd-His').'-'.bin2hex(random_bytes(2));
    }

    /** @return array<string, list<string>> part => paths from the root of the server that are there */
    public function parts(): array
    {
        $top = $this->names($this->place->save());
        $all = [];
        foreach (self::PARTS as $part => $pattern) {
            $all[$part] = array_values(array_map(fn (string $name): string => "{$this->place->save()}/$name", array_filter($top, fn (string $name): bool => preg_match($pattern, $name) === 1)));
        }
        $all['world'] = $top === [] ? [] : [$this->place->save()];
        $all['accounts'] = $this->there($this->place->accounts()) ? [$this->place->accounts()] : [];

        return $all;
    }

    /**
     * What a reset of these parts has still to move: what is there and not in the copy yet.
     *
     * @param  list<string>  $parts
     * @return list<array{from: string, to: string}>
     */
    public function toReset(array $parts, string $copy): array
    {
        $all = $this->parts();
        $paths = [];
        foreach ($parts as $part) {
            array_push($paths, ...$all[$part]);
        }
        // With the whole folder going, what lies in it does not move by itself.
        if (in_array('world', $parts, true)) {
            $paths = array_values(array_filter($paths, fn (string $path): bool => ! str_starts_with($path, $this->place->save().'/')));
        }

        return $this->into(self::COPIES."/$copy/", $paths);
    }

    /**
     * What putting a copy back has still to do: first what stands in the way goes into a copy of its own, then the old files return.
     *
     * @return array{away: list<array{from: string, to: string}>, back: list<array{from: string, to: string}>}
     */
    public function toBack(string $copy, ?string $keep): array
    {
        $from = self::COPIES."/$copy/";
        $paths = $this->held($copy);
        $now = array_values(array_filter($paths, $this->there(...)));
        $away = $keep === null ? [] : $this->into(self::COPIES."/$keep/", $now);
        // Nothing is written over: what stands there now is left, and blocked() names it.
        $back = [];
        foreach ($paths as $path) {
            if (! in_array($path, $now, true)) {
                $back[] = ['from' => $from.$path, 'to' => $path];
            }
        }

        return ['away' => $away, 'back' => $back];
    }

    /** @return list<string> what of this copy cannot go back, because something stands in its place */
    public function blocked(string $copy): array
    {
        return array_values(array_filter($this->held($copy), $this->there(...)));
    }

    /** Whether there is a file of a world in this copy at all, whichever world it is of. */
    public function holds(string $copy): bool
    {
        return $this->anyFile(self::COPIES."/$copy", 'note.json');
    }

    /** Whether this copy holds files of this world and of no other. */
    public function tells(string $copy): bool
    {
        $from = self::COPIES."/$copy/";
        $save = $this->place->save();

        return ($this->there($from.$save) || $this->there($from.$this->place->accounts()))
            && array_diff($this->names($from.dirname($save)), [basename($save)]) === [];
    }

    /** @return list<string> the paths from the root of the server that this copy would give back */
    private function held(string $copy): array
    {
        $from = self::COPIES."/$copy/";
        $save = $this->place->save();
        $db = $this->place->accounts();
        $held = $this->names($from.$save);
        // A whole world is told by its own files, so that a note that cannot be read changes nothing.
        $whole = array_intersect($held, ['map_t.bin', 'map_sand.bin', 'map_meta.bin']) !== [];
        $paths = $whole ? [$save] : array_map(fn (string $name): string => "$save/$name", $held);
        if ($this->there($from.$db)) {
            $paths[] = $db;
        }

        return $paths;
    }

    private function anyFile(string $folder, string $but = ''): bool
    {
        foreach ($this->files->in($folder) as $name => $entry) {
            if ((string) $name !== $but && (! $entry['folder'] || $this->anyFile("$folder/$name"))) {
                return true;
            }
        }

        return false;
    }

    /** @return bool whether putting this copy back would have to set files of today aside */
    public function inTheWay(string $copy): bool
    {
        return $this->toBack($copy, self::id())['away'] !== [];
    }

    /**
     * Moves, and makes the folders they need first.
     *
     * @param  list<array{from: string, to: string}>  $moves
     */
    public function move(array $moves): void
    {
        foreach (array_unique(array_map(fn (array $one): string => dirname($one['to']), $moves)) as $folder) {
            $folder === '.' || $this->files->folder($folder);
        }
        $this->files->move($moves);
    }

    /** @param list<string> $parts */
    public function note(string $copy, array $parts): void
    {
        $this->files->folder(self::COPIES."/$copy");
        $this->files->write(self::COPIES."/$copy/note.json", (string) json_encode(['at' => time(), 'parts' => $parts]));
    }

    /** @return list<array{id: string, at: int, parts: list<string>, damaged: bool}> */
    public function copies(): array
    {
        $all = [];
        foreach ($this->files->in(self::COPIES) as $id => $entry) {
            if ($entry['folder'] && preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}$/D', (string) $id) === 1) {
                $all[] = $this->shown((string) $id);
            }
        }
        usort($all, fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        return $all;
    }

    /** @return array{id: string, at: int, parts: list<string>, damaged: bool} a note that cannot be read never hides a copy */
    private function shown(string $id): array
    {
        try {
            // Notes of the first version listed every file, so they can be large.
            $note = json_decode($this->files->text(self::COPIES."/$id/note.json", 8_000_000) ?? '', true);
        } catch (Throwable $problem) {
            logger()->warning('zomboidtools: the note of a safety copy cannot be read', ['copy' => $id, 'problem' => $problem->getMessage()]);
            $note = null;
        }
        $good = is_array($note) && is_int($note['at'] ?? null) && is_array($note['parts'] ?? null);
        $at = (int) \DateTimeImmutable::createFromFormat('Ymd-His', substr($id, 0, 15), new \DateTimeZone('UTC'))?->getTimestamp();

        return ['id' => $id, 'at' => $good ? $note['at'] : $at, 'damaged' => ! $good,
            'parts' => $good ? array_values(array_intersect([...array_keys(self::PARTS), 'world', 'accounts'], $note['parts'])) : []];
    }

    public function has(string $copy): bool
    {
        return preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}$/D', $copy) === 1 && isset($this->files->in(self::COPIES)[$copy]);
    }

    /** Takes an emptied copy away. Only when no file of the world is left in it. */
    public function sweep(string $copy): void
    {
        $folder = self::COPIES."/$copy/";
        if ($this->names($folder.$this->place->save()) === [] && ! $this->there($folder.$this->place->accounts())) {
            $this->files->remove(rtrim($folder, '/'));
        }
    }

    public function forget(string $id): void
    {
        throw_unless($this->has($id), new Refused('no_copy', 404));
        $this->files->remove(self::COPIES."/$id");
    }

    /**
     * @param  list<string>  $paths
     * @return list<array{from: string, to: string}> without what the folder has already
     */
    private function into(string $folder, array $paths): array
    {
        $moves = [];
        foreach ($paths as $path) {
            $this->there($folder.$path) || $moves[] = ['from' => $path, 'to' => $folder.$path];
        }

        return $moves;
    }

    /** @return list<string> */
    private function names(string $folder): array
    {
        return array_map(strval(...), array_keys($this->files->in($folder)));
    }

    private function there(string $path): bool
    {
        return isset($this->files->in(dirname($path))[basename($path)]);
    }
}
