<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** Whether a server runs this game, and where on it things lie. All paths are seen from the root of the server. */
final readonly class Place
{
    public const string HOME = '/home/container';

    /** @param string $base the folder of the game's own files, the "cachedir" */
    private function __construct(public string $base, public string $name) {}

    public static function fits(Server $server): bool
    {
        $egg = $server->egg;
        $chosen = array_filter(array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) (new ExtensionSettings('zomboidtools')->get('eggs') ?? [])));
        if ($chosen !== []) {
            return in_array(mb_strtolower($egg->name), $chosen, true);
        }
        $marks = array_map(mb_strtolower(...), [...(array) $egg->inherit_features, ...$egg->tags->map(fn ($tag): string => $tag->slug)->all()]);

        return in_array('zomboid', $marks, true) || in_array('project-zomboid', $marks, true) || self::reads($server->startup, $egg->name);
    }

    public static function reads(string $startup, string $egg): bool
    {
        return str_contains($startup, 'ProjectZomboid') || str_contains($startup, 'zombie.network.GameServer') || preg_match('/zomboid/i', $egg) === 1;
    }

    public static function of(Server $server): self
    {
        return self::in($server->startupCommand());
    }

    public static function in(string $command): self
    {
        $word = function (string $option) use ($command): string {
            preg_match('/(?<![\w-])'.preg_quote($option, '/').'(?:=|\s+)(?:\\\\?"([^"\\\\]*)|\'([^\']*)|([^\s"\'\\\\;]+))/', $command, $part);

            return trim((string) end($part));
        };
        $name = $word('-servername');
        if (preg_match('/^[^\/\\\\\x00-\x1f]{1,64}$/uD', $name) !== 1 || trim($name, '. ') === '') {
            $name = 'servertest';
        }
        $base = $word('-cachedir');
        if (str_starts_with($base, self::HOME)) {
            $base = substr($base, strlen(self::HOME));
        }
        $base = trim($base, '/');
        if ($base === '' || preg_match('#(^|/)\.\.(/|$)|[\x00-\x1f\\\\]#', $base) === 1) {
            $base = 'Zomboid';
        }

        return new self($base, $name);
    }

    /** The place that a save folder, as save() gives it, belongs to; null when it is not one. */
    public static function fromSave(string $folder): ?self
    {
        if (preg_match('#^([^\x00-\x1f\\\\]+)/Saves/Multiplayer/([^/\x00-\x1f\\\\]{1,64})$#uD', $folder, $part) !== 1 || preg_match('#(^|/)\.\.(/|$)#', $folder) === 1 || trim($part[2], '. ') === '') {
            return null;
        }

        return new self($part[1], $part[2]);
    }

    public function ini(): string
    {
        return "$this->base/Server/$this->name.ini";
    }

    public function sandbox(): string
    {
        return "$this->base/Server/{$this->name}_SandboxVars.lua";
    }

    public function save(): string
    {
        return "$this->base/Saves/Multiplayer/$this->name";
    }

    public function accounts(): string
    {
        return "$this->base/db/$this->name.db";
    }

    /** Where the server keeps what it loads from the Workshop: it differs between images, so the first that is there counts. */
    public function workshops(): array
    {
        return ['steamapps/workshop', '.cache/Steam/steamapps/workshop', "$this->base/Steam/steamapps/workshop", 'Steam/steamapps/workshop', '.steam/steamapps/workshop'];
    }
}
