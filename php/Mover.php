<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Carries out a move, some files at a time. What is left is read from the folders each time, so a worker that was killed half way
 * loses nothing: the minute tick gives the work out again.
 */
final class Mover implements ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    public int $timeout = 55;

    public string $queue = 'standard';

    /** Seconds of work before the next worker takes over. */
    private const int BUDGET = 30;

    public function __construct(private readonly int $move) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $move = Move::query()->find($this->move);
        if ($move === null || $move->why !== null) {
            return;
        }
        $lock = Cache::lock('zomboidtools:files:'.$move->server_id, 60);
        if (! $lock->get()) {
            return;
        }
        if (self::waits($move)) {
            $lock->release();

            return;
        }
        // Three starts without one step done: the work kills its worker, and is not given out again by itself.
        if ((int) $move->tries >= 3) {
            $move->forceFill(['why' => 'stuck'])->save();
            $lock->release();

            return;
        }
        $move->forceFill(['tries' => (int) $move->tries + 1])->save();
        $more = false;
        try {
            $more = $this->work($move);
        } catch (Throwable $problem) {
            logger()->warning('zomboidtools: a move stopped', ['move' => $move->id, 'problem' => $problem->getMessage()]);
            $move->forceFill(['why' => 'node'])->save();
        } finally {
            $lock->release();
        }
        $more && self::dispatch($move->id);
    }

    private function work(Move $move): bool
    {
        $server = Server::query()->findOrFail($move->server_id);
        $console = new Console($server);
        $place = $move->place($server);
        if ($place === null) {
            $move->forceFill(['why' => 'folder'])->save();

            return false;
        }
        $world = new World(new ServerFiles($server), $place);
        $until = time() + self::BUDGET;
        $todo = $this->todo($world, $move);
        while ($todo !== []) {
            if (self::waits($move)) {
                return false;
            }
            // The panel cannot stop anybody from starting the server meanwhile, so it is asked before every step.
            if ($console->state() !== 'offline') {
                $move->forceFill(['why' => 'running'])->save();

                return false;
            }
            $some = array_splice($todo, 0, World::AT_ONCE);
            $world->move($some);
            $move->forceFill(['done' => min((int) $move->total, (int) $move->done + count($some)), 'beat' => time(), 'tries' => 0])->save();
            if ($todo === []) {
                // After what stood in the way, the old files come.
                $todo = $this->todo($world, $move);
            }
            if ($todo !== [] && time() >= $until) {
                return true;
            }
        }
        // Something new where an old file belongs is never written over, and the copy is not back while it is there.
        if ($move->kind === 'back' && $world->blocked($move->copy) !== []) {
            $move->forceFill(['why' => 'in_way'])->save();

            return false;
        }
        $this->finished($world, $move, $server);

        return false;
    }

    /**
     * Nothing of a server that is suspended, being installed or moving to another node may move. The move stays as it is, and the
     * minute gives it out again. Asked anew each time: it can change while files move.
     */
    private static function waits(Move $move): bool
    {
        $server = Server::query()->find($move->server_id);
        if ($server !== null && ! $server->isSuspended() && $server->status === null && $server->transfer === null) {
            return false;
        }
        $move->forceFill(['tries' => 0, 'beat' => time()])->save();

        return true;
    }

    /** @return list<array{from: string, to: string}> */
    private function todo(World $world, Move $move): array
    {
        if ($move->kind === 'reset') {
            return $world->toReset($move->parts, $move->copy);
        }
        $todo = $world->toBack($move->copy, $move->keep);

        return $todo['away'] !== [] ? $todo['away'] : $todo['back'];
    }

    private function finished(World $world, Move $move, Server $server): void
    {
        $move->delete();
        if ($move->kind === 'back') {
            $world->sweep($move->copy);

            return;
        }
        Zrzur::event('reset_done', $server, ['server' => $server->name], url("/server/$server->uuidShort/zomboidtools"));
        $owner = $server->user;
        $owner === null || Zrzur::person($owner, 'reset_done', ['server' => $server->name], url("/server/$server->uuidShort/zomboidtools"));
    }
}
