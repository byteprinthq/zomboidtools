<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Activity\ActivityLogService;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What every route needs: is this our game, may this person do it, a line in the activity log, and a way back. */
trait Guards
{
    private const array READ = ['file.read', 'file.read-content'];

    private const array WRITE = ['file.read', 'file.read-content', 'file.create', 'file.update'];

    private function may(Request $request, Server $server, string $ours, string ...$panel): void
    {
        foreach (["ext.zomboidtools.$ours", ...$panel] as $right) {
            abort_unless($request->user()->can($right, $server), 403);
        }
        throw_unless(Place::fits($server), new Refused('game', 404));
    }

    /** @param array<string, mixed> $about */
    private function log(Server $server, string $what, array $about = []): void
    {
        app(ActivityLogService::class)->event("server:zomboidtools.$what")->subject($server)->property($about)->log();
    }

    /** One change to the files of a server at a time. */
    private function alone(Server $server, \Closure $work): mixed
    {
        $lock = Cache::lock('zomboidtools:files:'.$server->id, 60);
        throw_unless($lock->get(), new Refused('busy'));
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** The file as it was, before it is written over. */
    private function keep(ServerFiles $files, string $kind, string $content): void
    {
        $folder = ServerFiles::OURS.'/history';
        $files->folder($folder);
        // Named to the millionth of a second, so that two copies within one second keep their order.
        $files->write("$folder/$kind-".(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd-His-u').'.bak', $content);
        $old = array_slice($this->history($files, $kind), max(1, (int) (new ExtensionSettings('zomboidtools')->get('copies') ?? 20)));
        if ($old !== []) {
            $files->remove(...array_map(fn (array $one): string => "$folder/{$one['file']}", $old));
        }
    }

    /** Of the settings file only these lines are kept: the rest holds the passwords of the server and of its remote console. */
    private static function modLines(string $ini): string
    {
        $lines = '';
        foreach (['WorkshopItems', 'Mods', 'Map'] as $key) {
            $value = Ini::get($ini, $key);
            $lines .= $value === null ? '' : "$key=$value\n";
        }

        return $lines;
    }

    /** Copies of the whole settings file, as the first version made them, are cut down to the same lines. */
    private function cutDown(ServerFiles $files): void
    {
        $folder = ServerFiles::OURS.'/history';
        foreach (array_map(strval(...), array_keys($files->in($folder))) as $name) {
            if (preg_match('/^ini-(\d{8}-\d{6}-\d+)\.bak$/D', $name, $part) !== 1) {
                continue;
            }
            $old = $files->text("$folder/$name");
            if ($old !== null) {
                $files->write("$folder/mods-{$part[1]}.bak", self::modLines($old));
                $files->remove("$folder/$name");
            }
        }
    }

    /** @return list<array{file: string, at: int}> the newest first */
    private function history(ServerFiles $files, string $kind): array
    {
        $kind === 'mods' && $this->cutDown($files);
        $all = [];
        foreach ($files->in(ServerFiles::OURS.'/history') as $name => $entry) {
            if (preg_match('/^'.$kind.'-(\d{8}-\d{6})-\d+\.bak$/', (string) $name, $part) === 1) {
                $all[] = ['file' => (string) $name, 'at' => (int) \DateTimeImmutable::createFromFormat('Ymd-His', $part[1], new \DateTimeZone('UTC'))?->getTimestamp()];
            }
        }
        usort($all, fn (array $a, array $b): int => $b['file'] <=> $a['file']);

        return $all;
    }
}
