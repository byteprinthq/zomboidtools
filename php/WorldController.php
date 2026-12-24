<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

final class WorldController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'world', ...self::READ);
        $world = $this->world($server);
        $parts = [];
        foreach ($world->parts() as $id => $paths) {
            $parts[] = ['id' => $id, 'names' => array_map(basename(...), array_slice($paths, 0, 40)), 'count' => count($paths)];
        }

        $move = Move::query()->where('server_id', $server->id)->first();

        return new JsonResponse(['state' => (new Console($server))->state(), 'folder' => Place::of($server)->save(), 'parts' => $parts, 'copies' => $world->copies(), 'move' => $move?->shown()]);
    }

    public function reset(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'world', ...self::WRITE);
        $parts = $request->validate(['parts' => ['required', 'array', 'list', 'min:1'], 'parts.*' => ['string', 'distinct', 'in:zombies,map,vehicles,characters,world,accounts']])['parts'];
        $this->off($server);
        $move = $this->alone($server, function () use ($server, $parts): Move {
            $this->free($server);
            $world = $this->world($server);
            $copy = World::id();
            $total = count($world->toReset($parts, $copy));
            throw_if($total === 0, new Refused('nothing'));
            // Written before anything moves: whatever stops the move, the copy is known.
            $world->note($copy, $parts);

            return Move::query()->create(['server_id' => $server->id, 'kind' => 'reset', 'copy' => $copy, 'parts' => $parts, 'folder' => Place::of($server)->save(), 'total' => $total, 'beat' => time()]);
        });
        foreach ($parts as $part) {
            $this->log($server, "reset_$part");
        }
        Mover::dispatch($move->id);

        return $this->index($request, $server);
    }

    public function back(Request $request, Server $server, string $copy): JsonResponse
    {
        $this->may($request, $server, 'world', 'file.delete', ...self::WRITE);
        $this->off($server);
        $move = $this->alone($server, function () use ($server, $copy): Move {
            $this->free($server);

            return Move::query()->create($this->planBack($server, $copy, Place::of($server)));
        });
        $this->log($server, 'restore');
        Mover::dispatch($move->id);

        return $this->index($request, $server);
    }

    /** Goes on with a move that stopped. */
    public function again(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'world', 'file.delete', ...self::WRITE);
        $this->off($server);
        $move = $this->alone($server, function () use ($server): Move {
            $move = $this->stopped($server);
            $place = $move->place($server) ?? throw new Refused('folder');
            $change = ['why' => null, 'beat' => time(), 'tries' => 0];
            // What stands in the way goes into a new copy of its own: the one from the start may hold the same names already.
            if ($move->why === 'in_way') {
                $world = new World(new ServerFiles($server), $place);
                $keep = World::id();
                $todo = $world->toBack($move->copy, $keep);
                if ($todo['away'] !== []) {
                    $world->note($keep, $move->parts);
                    $change += ['keep' => $keep, 'total' => (int) $move->done + count($todo['away']) * 2 + count($todo['back'])];
                }
            }
            $move->forceFill($change)->save();

            return $move;
        });
        Mover::dispatch($move->id);

        return $this->index($request, $server);
    }

    /** A reset that stopped half way: what it moved goes back. */
    public function undo(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'world', 'file.delete', ...self::WRITE);
        $this->off($server);
        $move = $this->alone($server, function () use ($server): ?Move {
            $old = $this->stopped($server);
            throw_unless($old->kind === 'reset', new Refused('unfinished'));
            // Nothing had moved yet: there is nothing to put back.
            if (! $this->world($server)->holds($old->copy)) {
                $old->delete();

                return null;
            }
            $new = $this->planBack($server, $old->copy, $old->place($server) ?? throw new Refused('folder'));

            // The stop is forgotten only together with the start of the way back, whatever fails before.
            return DB::transaction(function () use ($old, $new): Move {
                $old->delete();

                return Move::query()->create($new);
            });
        });
        if ($move !== null) {
            $this->log($server, 'restore');
            Mover::dispatch($move->id);
        }

        return $this->index($request, $server);
    }

    public function forget(Request $request, Server $server, string $copy): JsonResponse
    {
        $this->may($request, $server, 'world', 'file.delete', ...self::READ);
        $this->alone($server, function () use ($server, $copy): void {
            // The copy of an unfinished move holds a part of the world.
            throw_if(Move::query()->where('server_id', $server->id)->where(fn ($query) => $query->where('copy', $copy)->orWhere('keep', $copy))->exists(), new Refused('unfinished'));
            $this->world($server)->forget($copy);
        });
        $this->log($server, 'copy_deleted');

        return $this->index($request, $server);
    }

    /**
     * Everything the way back needs before its row is written.
     *
     * @return array<string, mixed> the row
     */
    private function planBack(Server $server, string $copy, Place $place): array
    {
        $world = new World(new ServerFiles($server), $place);
        throw_unless($world->has($copy), new Refused('no_copy', 404));
        $keep = $world->inTheWay($copy) ? World::id() : null;
        $todo = $world->toBack($copy, $keep);
        throw_if($todo['away'] === [] && $todo['back'] === [], new Refused('no_copy', 404));
        $parts = collect($world->copies())->firstWhere('id', $copy)['parts'] ?? [];
        $keep === null || $world->note($keep, $parts);
        $total = count($todo['away']) * 2 + count($todo['back']);

        return ['server_id' => $server->id, 'kind' => 'back', 'copy' => $copy, 'keep' => $keep, 'parts' => $parts, 'folder' => $place->save(), 'total' => $total, 'beat' => time()];
    }

    private function free(Server $server): void
    {
        throw_if(Move::query()->where('server_id', $server->id)->exists(), new Refused('unfinished'));
    }

    /** The move that stopped, or whose worker went away. One that is at work is left alone. */
    private function stopped(Server $server): Move
    {
        $move = Move::query()->where('server_id', $server->id)->first();
        throw_if($move === null, new Refused('no_copy', 404));
        throw_unless($move->why !== null || $move->shown()['stalled'], new Refused('busy'));

        return $move;
    }

    private function off(Server $server): void
    {
        throw_unless((new Console($server))->state() === 'offline', new Refused('running'));
    }

    private function world(Server $server): World
    {
        return new World(new ServerFiles($server), Place::of($server));
    }
}
