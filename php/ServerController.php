<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** The overview, messages to the players and restarts. */
final class ServerController
{
    use Guards;

    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['fits' => Place::fits($server)]);
    }

    public function overview(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $place = Place::of($server);
        $user = $request->user();
        $reads = $user->can('file.read', $server) && $user->can('file.read-content', $server);
        $files = new ServerFiles($server);
        $data = ['state' => (new Console($server))->state(), 'name' => $place->name, 'ini' => null, 'clock' => null, 'maxPlayers' => null, 'others' => [], 'restart' => Plan::of($server)->shown(), 'move' => Move::query()->where('server_id', $server->id)->first()?->shown()];
        if ($reads) {
            $ini = $files->text($place->ini());
            $data['ini'] = $ini !== null;
            if ($ini === null) {
                // A server name that does not match the files is the usual reason for "nothing I change does anything".
                $data['others'] = array_values(array_map(fn (string $name): string => substr($name, 0, -4), array_filter(array_map(strval(...), array_keys($files->in("$place->base/Server"))), fn (string $name): bool => str_ends_with($name, '.ini'))));
            } else {
                $data['maxPlayers'] = (int) (Ini::get($ini, 'MaxPlayers') ?? 0) ?: null;
            }
            $save = $files->in($place->save());
            if (isset($save['map_t.bin']) && $save['map_t.bin']['size'] < 500_000) {
                $clock = Clock::read((string) $files->text($place->save().'/map_t.bin', 500_000));
                $data['clock'] = $clock === null ? null : $clock + ['saved' => $save['map_t.bin']['changed']];
            }
        }

        return new JsonResponse($data);
    }

    public function announce(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart', 'control.console');
        $text = (string) $request->validate(['text' => ['required', 'string', 'max:200']])['text'];
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));
        $answer = $console->tell(Watch::say($text), 3);
        $this->log($server, 'announce', ['text' => $text]);

        return new JsonResponse(['answer' => $answer]);
    }

    public function restart(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart', 'control.restart', 'control.console');
        $data = $request->validate(['minutes' => ['required', 'integer', 'in:1,5,10,15,30'], 'message' => ['nullable', 'string', 'max:200']]);
        throw_unless((new Console($server))->state() === 'running', new Refused('offline'));
        $plan = Plan::of($server);
        $plan->forceFill(['user_id' => $request->user()->id, 'message' => $data['message'] ?? null, 'note' => null]);
        $plan->plan((int) $data['minutes'], 'hand');
        $plan->save();
        Watch::coming($server, (int) $data['minutes']);
        // The first warning at once, not at the next full minute.
        Watch::one($plan);
        $this->log($server, 'restart', ['minutes' => (int) $data['minutes']]);

        return new JsonResponse($plan->shown());
    }

    public function cancel(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart', 'control.restart', 'control.console');
        $plan = Plan::of($server);
        $told = ($plan->said ?? []) !== [];
        // In one step, so that the worker about to restart sees it or has already claimed the restart.
        if ($plan->exists && Plan::query()->whereKey($plan->id)->whereNotNull('at')->update(['at' => null, 'reason' => null, 'said' => null]) === 1) {
            $console = new Console($server);
            $told && $console->state() === 'running' && $console->say(Watch::say(Watch::words('restarts.called_off', $request->user()->language)));
            $this->log($server, 'restart_off');
        }

        return new JsonResponse($plan->refresh()->shown());
    }

    public function watch(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'restart', 'control.restart', 'control.console');
        $data = $request->validate(['watch' => ['required', 'boolean'], 'delay' => ['required', 'integer', 'in:1,5,10,15,30'], 'message' => ['nullable', 'string', 'max:200']]);
        $plan = Plan::of($server);
        throw_if($data['watch'] && ! $plan->watch && Allowed::limit($server, 'watch', true) === false, new Refused('plan'));
        throw_if($data['watch'] && ! Steam::on(), new Refused('steam_off'));
        $plan->forceFill(['user_id' => $request->user()->id, 'watch' => (bool) $data['watch'], 'delay' => (int) $data['delay'], 'message' => $data['message'] ?? null, 'note' => null, 'checked_at' => 0])->save();
        $this->log($server, $data['watch'] ? 'watch_on' : 'watch_off');

        return new JsonResponse($plan->shown());
    }
}
