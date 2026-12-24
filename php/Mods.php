<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * The mods of a server: the two lists of the ini (Workshop items to download, mods to switch on), the order of the maps, and what
 * the downloaded folders really hold.
 */
final class Mods
{
    /** The map of the game itself. Maps of mods have to stand before it. */
    public const string BASE = 'Muldraugh, KY';

    /** Seconds for looking into folders in one request. What was seen is kept, so the next request goes on. */
    private const int BUDGET = 20;

    private ?string $root = null;

    private float $until;

    public function __construct(private readonly Server $server, private readonly ServerFiles $files, private readonly Place $place) {}

    /** @return array{items: list<string>, mods: list<string>, maps: list<string>} */
    public static function lists(string $ini): array
    {
        return ['items' => Ini::list(Ini::get($ini, 'WorkshopItems')), 'mods' => Ini::list(Ini::get($ini, 'Mods')), 'maps' => Ini::list(Ini::get($ini, 'Map'))];
    }

    /** Build 42 writes a backslash before a mod's id in some versions; the id is the same with and without. */
    public static function bare(string $mod): string
    {
        return ltrim($mod, '\\');
    }

    /** @return array{id: string, name: string, require: list<string>} */
    public static function info(string $text, string $folder): array
    {
        $said = [];
        foreach (preg_split('/\r?\n/', mb_scrub((string) preg_replace('/^\xEF\xBB\xBF/', '', $text))) as $line) {
            if (preg_match('/^\s*(\w+)\s*=(.*)$/u', $line, $part) === 1) {
                $said[strtolower($part[1])] ??= trim($part[2]);
            }
        }

        return [
            'id' => mb_substr(($said['id'] ?? '') !== '' ? $said['id'] : $folder, 0, 100),
            'name' => mb_substr(($said['name'] ?? '') !== '' ? $said['name'] : $folder, 0, 150),
            'require' => array_values(array_filter(array_map(fn (string $one): string => self::bare(trim($one)), explode(',', $said['require'] ?? '')))),
        ];
    }

    /**
     * When Steam wrote down each downloaded copy.
     *
     * @return array<string, int>|null null: the file Steam writes is not there
     */
    public function installed(): ?array
    {
        $root = $this->root();
        $text = $root === null ? null : $this->files->text("$root/appworkshop_108600.acf", 2_000_000);

        return $text === null ? null : Vdf::installed($text);
    }

    private function root(): ?string
    {
        if ($this->root !== null) {
            return $this->root ?: null;
        }
        foreach ($this->place->workshops() as $root) {
            if (isset($this->files->in($root)['content']) && isset($this->files->in("$root/content")['108600'])) {
                return $this->root = $root;
            }
        }
        $this->root = '';

        return null;
    }

    /**
     * @param  list<string>  $items
     * @return array{found: bool, partial: bool, items: array<string, list<array<string, mixed>>|null>, local: list<array<string, mixed>>}
     */
    public function downloaded(array $items): array
    {
        $this->until = microtime(true) + self::BUDGET;
        $root = $this->root();
        $there = $root === null ? [] : $this->files->in("$root/content/108600");
        $stamps = $root === null ? [] : ($this->installed() ?? []);
        $partial = false;
        $all = [];
        foreach ($items as $item) {
            if (! ctype_digit($item) || ! isset($there[$item])) {
                $all[$item] = null;

                continue;
            }
            $key = "zomboidtools:item:{$this->server->id}:$item:".($stamps[$item] ?? 0).':'.$there[$item]['changed'];
            $mods = Cache::get($key);
            if ($mods === null) {
                if (microtime(true) > $this->until) {
                    $partial = true;
                    $all[$item] = null;

                    continue;
                }
                $mods = $this->folder("$root/content/108600/$item/mods");
                Cache::put($key, $mods, 3600);
            }
            $all[$item] = $mods;
        }

        return ['found' => $root !== null, 'partial' => $partial, 'items' => $all, 'local' => $this->folder("{$this->place->base}/mods")];
    }

    /** @return list<array{id: string, name: string, require: list<string>, maps: list<string>}> */
    private function folder(string $mods): array
    {
        $all = [];
        foreach (array_slice($this->files->in($mods), 0, 60, true) as $name => $entry) {
            if (! $entry['folder']) {
                continue;
            }
            $inside = $this->files->in("$mods/$name");
            // Build 41 keeps mod.info at the top; Build 42 in "common" or in a folder named after the version.
            $versions = array_values(array_filter(array_keys($inside), fn (int|string $one): bool => preg_match('/^42(\.\d+)*$/', (string) $one) === 1 && $inside[$one]['folder']));
            rsort($versions, SORT_NATURAL);
            $places = [...array_map(fn (int|string $one): string => "/$one", $versions), ...(isset($inside['common']) ? ['/common'] : []), ''];
            $info = null;
            $maps = [];
            foreach ($places as $under) {
                $files = $this->files->in("$mods/$name$under");
                if ($info === null && isset($files['mod.info']) && $files['mod.info']['size'] < 65536) {
                    $text = $this->files->text("$mods/$name$under/mod.info", 65536);
                    $info = $text === null ? null : self::info($text, (string) $name);
                }
                if (isset($files['media']) && isset($this->files->in("$mods/$name$under/media")['maps'])) {
                    foreach ($this->files->in("$mods/$name$under/media/maps") as $map => $one) {
                        $one['folder'] && $maps[(string) $map] = true;
                    }
                }
            }
            if ($info !== null) {
                $all[] = $info + ['maps' => array_map(strval(...), array_keys($maps))];
            }
        }

        return $all;
    }

    /**
     * What is wrong with the three lists, and the lists as they should be. Nothing is thrown away that is not double.
     *
     * @param  array{items: list<string>, mods: list<string>, maps: list<string>}  $lists
     * @param  array{found: bool, partial: bool, items: array<string, list<array<string, mixed>>|null>, local: list<array<string, mixed>>}  $seen
     * @return array{warnings: list<array{kind: string, name: string, other?: string}>, repair: array{items: list<string>, mods: list<string>, maps: list<string>}}
     */
    public static function check(array $lists, array $seen): array
    {
        $warnings = [];
        $say = function (string $kind, string $name, ?string $other = null) use (&$warnings): void {
            $warnings[] = ['kind' => $kind, 'name' => $name] + ($other === null ? [] : ['other' => $other]);
        };
        foreach (['items' => 'double_item', 'mods' => 'double_mod', 'maps' => 'double_map'] as $which => $kind) {
            $counts = array_count_values($which === 'mods' ? array_map(self::bare(...), $lists[$which]) : $lists[$which]);
            foreach ($counts as $name => $times) {
                $times > 1 && $say($kind, (string) $name);
            }
        }
        $known = [];
        $complete = ! $seen['partial'];
        foreach ($seen['local'] as $mod) {
            $known[$mod['id']] ??= $mod + ['item' => null];
        }
        foreach ($seen['items'] as $item => $mods) {
            $item = (string) $item;
            if (! ctype_digit($item)) {
                $say('bad_item', $item);
            } elseif ($mods === null) {
                $complete = false;
                $seen['partial'] || $say('not_downloaded', $item);
            } else {
                foreach ($mods as $mod) {
                    if (isset($known[$mod['id']]) && $known[$mod['id']]['item'] !== null) {
                        $say('twice_provided', $mod['id'], $item);
                    }
                    $known[$mod['id']] ??= $mod + ['item' => $item];
                }
            }
        }
        $on = array_values(array_unique(array_map(self::bare(...), $lists['mods'])));
        $slash = array_filter($lists['mods'], fn (string $one): bool => str_starts_with($one, '\\')) !== [];
        foreach ($seen['items'] as $item => $mods) {
            if ($mods !== null && $mods !== [] && array_intersect(array_column($mods, 'id'), $on) === []) {
                $say('item_off', (string) $item, $mods[0]['name']);
            }
        }
        // Every mod after what it needs; what is needed and downloaded is switched on.
        $order = [];
        $visiting = [];
        $add = function (string $id) use (&$add, &$order, &$visiting, $known): void {
            if (in_array($id, $order, true) || isset($visiting[$id])) {
                return;
            }
            $visiting[$id] = true;
            foreach ($known[$id]['require'] ?? [] as $need) {
                isset($known[$need]) && $add($need);
            }
            $order[] = $id;
        };
        foreach ($on as $place => $id) {
            if ($complete && ! isset($known[$id])) {
                $say('missing_mod', $id);
            }
            foreach ($known[$id]['require'] ?? [] as $need) {
                $at = array_search($need, $on, true);
                if ($at === false) {
                    (isset($known[$need]) || $complete) && $say(isset($known[$need]) ? 'need_off' : 'need_gone', $id, $need);
                } elseif ($at > $place) {
                    $say('need_order', $id, $need);
                }
            }
            $add($id);
        }
        $maps = array_values(array_unique($lists['maps']));
        $base = array_search(self::BASE, $maps, true);
        $wanted = [];
        foreach ($order as $id) {
            foreach ($known[$id]['maps'] ?? [] as $map) {
                $wanted[$map] = $id;
            }
        }
        foreach ($wanted as $map => $id) {
            $map = (string) $map;
            $at = array_search($map, $maps, true);
            if ($at === false) {
                $say('map_missing', $map, $id);
            } elseif ($base !== false && $at > $base && $map !== self::BASE) {
                $say('map_order', $map, $id);
            }
        }
        $offered = [];
        foreach ($known as $id => $mod) {
            foreach ($mod['maps'] as $map) {
                $offered[$map][] = (string) $id;
            }
        }
        foreach ($maps as $map) {
            if ($map !== self::BASE && isset($offered[$map]) && ! isset($wanted[$map])) {
                $say('map_off', $map, $offered[$map][0]);
            }
        }
        if ($base === false && $wanted !== []) {
            $say('map_base', self::BASE);
        }
        // Maps of mods first (those listed keep their order), then the rest, then the game's own map.
        $mine = array_values(array_filter($maps, fn (string $map): bool => isset($wanted[$map]) && $map !== self::BASE));
        foreach (array_keys($wanted) as $map) {
            $map = (string) $map;
            $map !== self::BASE && ! in_array($map, $mine, true) && $mine[] = $map;
        }
        $rest = array_values(array_filter($maps, fn (string $map): bool => ! in_array($map, $mine, true) && $map !== self::BASE && ! (isset($offered[$map]) && ! isset($wanted[$map]))));
        $fixed = [...$mine, ...$rest, ...($base !== false || $wanted !== [] ? [self::BASE] : [])];

        return ['warnings' => $warnings, 'repair' => [
            'items' => array_values(array_unique(array_filter($lists['items'], ctype_digit(...)))),
            'mods' => array_map(fn (string $id): string => ($slash ? '\\' : '').$id, $order),
            'maps' => $fixed,
        ]];
    }
}
