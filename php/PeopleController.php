<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** People are changed only by the game's own commands; its database of accounts is read and never written. */
final class PeopleController
{
    use Guards;

    public const array LEVELS = ['admin', 'moderator', 'overseer', 'gm', 'observer', 'none'];

    /** A name between quotes: no quote, no backslash, nothing invisible. */
    private const string NAME = '/^[^"\\\\\p{C}]{1,64}$/uD';

    public function index(Request $request, Server $server, Accounts $accounts): JsonResponse
    {
        $this->may($request, $server, 'people', ...self::READ);
        $files = new ServerFiles($server);
        $path = Place::of($server)->accounts();

        return new JsonResponse($accounts->read($files, $path) + ['path' => $path, 'state' => (new Console($server))->state(), 'levels' => self::LEVELS]);
    }

    public function online(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'control.console');
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));

        return new JsonResponse(['players' => $console->players() ?? throw new Refused('silent')]);
    }

    public function act(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'people', 'control.console');
        $data = $request->validate([
            'do' => ['required', 'in:kick,ban,unban,banid,unbanid,level,add,remove'],
            'name' => ['required_unless:do,banid,unbanid', 'nullable', 'string', 'regex:'.self::NAME],
            'steamid' => ['required_if:do,banid,unbanid', 'nullable', 'string', 'regex:/^7656\d{13}$/D'],
            'level' => ['required_if:do,level', 'nullable', 'in:'.implode(',', self::LEVELS)],
            'reason' => ['nullable', 'string', 'max:120'],
            'ip' => ['sometimes', 'boolean'],
            'password' => ['required_if:do,add', 'nullable', 'string', 'regex:/^[^"\\\\\s\p{C}]{1,64}$/uD'],
        ]);
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));
        $name = $data['name'] ?? '';
        $reason = trim((string) preg_replace('/[\x00-\x1f\x7f"\\\\]+/', ' ', $data['reason'] ?? ''));
        $why = $reason === '' ? '' : " -r \"$reason\"";
        $command = match ($data['do']) {
            'kick' => "kickuser \"$name\"$why",
            'ban' => "banuser \"$name\"".(($data['ip'] ?? false) ? ' -ip' : '').$why,
            'unban' => "unbanuser \"$name\"",
            'banid' => "banid {$data['steamid']}",
            'unbanid' => "unbanid {$data['steamid']}",
            'level' => "setaccesslevel \"$name\" \"{$data['level']}\"",
            'add' => "adduser \"$name\" \"{$data['password']}\"",
            'remove' => "removeuserfromwhitelist \"$name\"",
        };
        $answer = $console->tell($command);
        if ($data['do'] === 'add') {
            $answer = str_replace($data['password'], '•••', $answer);
        }
        $this->log($server, "people_{$data['do']}", ['name' => $name !== '' ? $name : $data['steamid']]);

        return new JsonResponse(['answer' => $answer]);
    }
}
