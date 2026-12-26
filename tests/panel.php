<?php

// Every route and whole jobs, through the real panel and a real node, with a server that only pretends to be the game.
//   docker build -t byteprint-zomboid-test:1 tests
//   docker cp . <panel>:/tmp/zmbtl && docker exec <panel> php /tmp/zmbtl/tests/panel.php          (add "keep" to leave the server there, "clean" to remove it)
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Daemon;
use ToolsforProjectZomboid\Plan;
use ToolsforProjectZomboid\Watch;

require __DIR__.'/setup.php';

try {
    $names = function (string $folder) use (&$server): array {
        $found = array_map(strval(...), array_keys(rescue(fn () => (new \ToolsforProjectZomboid\ServerFiles($server))->in($folder), [], false)));
        sort($found);

        return $found;
    };
    // Who gets in, on every route. A viewer has only "view" and may list files.
    $sum = str_repeat('a', 40);
    $routes = [
        ['GET', '/here', [], 200], ['GET', '/overview', [], 200], ['POST', '/announce', ['text' => 'x'], 403], ['POST', '/restart', ['minutes' => 5], 403], ['DELETE', '/restart', [], 403], ['PUT', '/watch', ['watch' => true, 'delay' => 5], 403],
        ['GET', '/mods', [], 403], ['POST', '/mods/look', ['text' => '123456'], 403], ['PUT', '/mods', ['sum' => $sum, 'items' => [], 'mods' => [], 'maps' => []], 403], ['POST', '/mods/undo', [], 403],
        ['GET', '/sandbox', [], 403], ['PUT', '/sandbox', ['sum' => $sum, 'values' => ['Zombies' => 1]], 403], ['POST', '/sandbox/undo', [], 403],
        ['GET', '/people', [], 403], ['GET', '/people/online', [], 403], ['POST', '/people', ['do' => 'kick', 'name' => 'Mara'], 403],
        ['GET', '/world', [], 403], ['POST', '/world/reset', ['parts' => ['zombies']], 403], ['POST', '/world/copies/20260101-000000-abcd', [], 403], ['DELETE', '/world/copies/20260101-000000-abcd', [], 403],
        ['POST', '/world/move', [], 403], ['DELETE', '/world/move', [], 403],
    ];
    foreach ($routes as [$method, $path, $body, $want]) {
        $is("viewer $method $path", $want, $ask($viewer, $method, $path, $body));
        $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
        $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
    }

    // Before the first start: nothing there, said plainly.
    $is('overview before', 200, $ask($full, 'GET', '/overview'));
    $is('no ini yet', [false, 'Muldraugh', null], [$json('ini'), $json('name'), $json('clock')]);
    $is('mods before', 200, $ask($full, 'GET', '/mods'));
    $is('mods says so', false, $json('ini'));
    $is('sandbox before', [200, false], [$ask($full, 'GET', '/sandbox'), $json('found')]);
    $is('people before', [200, false], [$ask($full, 'GET', '/people'), $json('found')]);
    $is('nothing to reset', [409, 'nothing'], [$ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]), $json('stop')]);
    $is('no announce while off', [409, 'offline'], [$ask($full, 'POST', '/announce', ['text' => 'x']), $json('stop')]);

    $power('start');
    $is('runs', 'running', $state());

    // Overview
    $ask($full, 'GET', '/overview');
    $is('overview', ['running', true, 42, '1993-08-18', '13:30', 16], [$json('state'), $json('ini'), $json('clock.day'), $json('clock.date'), $json('clock.time'), $json('maxPlayers')]);
    $is('online', [200, ['Rosewood Ranger', 'Mara']], [$ask($full, 'GET', '/people/online'), $json('players')]);

    // Mods: write a list with problems, see them, repair, undo.
    $steam();
    $is('mods', 200, $ask($full, 'GET', '/mods'));
    $first = $json('sum');
    $is('empty', [[], ['Muldraugh, KY']], [$json('lists.items'), $json('lists.maps')]);
    $wish = ['sum' => $first, 'items' => ['2900000001', '2900000002'], 'mods' => ['RiverTown', 'Ghost', 'RiverTown'], 'maps' => ['Muldraugh, KY']];
    $before = $files->getContent('/.cache/Server/Muldraugh.ini');
    $steam();
    $is('save', 200, $ask($full, 'PUT', '/mods', $wish));
    $after = $files->getContent('/.cache/Server/Muldraugh.ini');
    $is('only two lines changed', str_replace(["Mods=\n", "WorkshopItems=\n"], ["Mods=RiverTown;Ghost;RiverTown\n", "WorkshopItems=2900000001;2900000002\n"], $before), $after);
    $ask($full, 'GET', '/mods');
    $steam();
    $ask($full, 'GET', '/mods');
    $kinds = array_column($json('warnings'), 'kind');
    sort($kinds);
    $is('warnings', ['double_mod', 'item_off', 'map_missing', 'missing_mod', 'need_off'], $kinds);
    $repair = $json('repair');
    $is('repair', [['RiverLib', 'RiverTown', 'Ghost'], ['RiverTownMap', 'Muldraugh, KY']], [$repair['mods'], $repair['maps']]);
    $is('found in the folders', ['RiverLib', 'RiverTown'], array_column($json('items.0.mods'), 'id'));
    $is('build 42 folder read', ['OldTrucks'], array_column($json('items.1.mods'), 'id'));
    $is('a stale page cannot write', [409, 'changed'], [$ask($full, 'PUT', '/mods', $wish), $json('stop')]);
    $ask($full, 'GET', '/mods');
    $is('save repaired', 200, $ask($full, 'PUT', '/mods', ['sum' => $json('sum')] + $repair));
    $is('undo', 200, $ask($full, 'POST', '/mods/undo'));
    $is('undone', ['RiverTown', 'Ghost', 'RiverTown'], $json('lists.mods'));
    foreach ([['mods' => ['a;RCONPassword=x']], ['mods' => ["a\nPassword=x"]], ['maps' => ["x\ry"]], ['items' => ['1;2']], ['items' => ['abc']]] as $n => $bad) {
        $ask($full, 'GET', '/mods');
        $is("bad list $n", 422, $ask($full, 'PUT', '/mods', $bad + ['sum' => $json('sum'), 'items' => [], 'mods' => [], 'maps' => []]));
    }
    $steam();
    $is('look', 200, $ask($full, 'POST', '/mods/look', ['text' => "https://steamcommunity.com/sharedfiles/filedetails/?id=2900000001\n2900000002"]));
    $is('looked', [['2900000001', '2900000002'], 'Old Trucks'], [array_column($json('items'), 'id'), $json('items.1.title')]);
    $is('look at nothing', [422, 'no_id'], [$ask($full, 'POST', '/mods/look', ['text' => 'hello']), $json('stop')]);

    // With Plans: a limit, and lowering it takes nothing away.
    \Plans\Plans::$limits = ['mods' => 1];
    $ask($full, 'GET', '/mods');
    $is('limit shown', 1, $json('limit'));
    $is('keeping what is there is allowed', 200, $ask($full, 'PUT', '/mods', ['sum' => $json('sum'), 'items' => ['2900000001', '2900000002'], 'mods' => ['RiverTown'], 'maps' => ['Muldraugh, KY']]));
    $is('more is not', [409, 'limit'], [$ask($full, 'PUT', '/mods', ['sum' => $json('sum'), 'items' => ['2900000001', '2900000002', '2900000003'], 'mods' => [], 'maps' => []]), $json('stop')]);
    \Plans\Plans::$limits = [];

    // Sandbox
    $ask($full, 'GET', '/sandbox');
    $fields = collect($json('fields'))->keyBy('path');
    $is('sandbox read', [true, 4, 6, 0.65], [$json('readable'), $fields['Zombies']['value'], count($fields['Zombies']['options']), $fields['ZombieConfig.PopulationMultiplier']['value']]);
    $lua = $files->getContent('/.cache/Server/Muldraugh_SandboxVars.lua');
    $first = $json('sum');
    $is('sandbox save', 200, $ask($full, 'PUT', '/sandbox', ['sum' => $first, 'values' => ['Zombies' => 2, 'ZombieLore.Speed' => 3, 'StarterKit' => true, 'ZombieConfig.PopulationMultiplier' => 2]]));
    $new = $files->getContent('/.cache/Server/Muldraugh_SandboxVars.lua');
    $is('only the values changed', str_replace(['Zombies = 4', 'Speed = 2', 'StarterKit = false', 'PopulationMultiplier = 0.65'], ['Zombies = 2', 'Speed = 3', 'StarterKit = true', 'PopulationMultiplier = 2.0'], $lua), $new);
    $is('stale sandbox', [409, 'changed'], [$ask($full, 'PUT', '/sandbox', ['sum' => $first, 'values' => ['Zombies' => 1]]), $json('stop')]);
    $ask($full, 'GET', '/sandbox');
    foreach ([['Zombies' => 'os.execute()'], ['Nope' => 1], ['StarterKit' => 1]] as $n => $bad) {
        $is("bad sandbox $n", 422, $ask($full, 'PUT', '/sandbox', ['sum' => $json('sum') ?? sha1($new), 'values' => $bad]));
    }
    $is('sandbox undo', 200, $ask($full, 'POST', '/sandbox/undo'));
    $is('back byte for byte', $lua, $files->getContent('/.cache/Server/Muldraugh_SandboxVars.lua'));
    $files->putContent('/.cache/Server/Muldraugh_SandboxVars.lua', 'SandboxVars = { a = os.exit() }');
    $is('code is not read', [200, false, []], [$ask($full, 'GET', '/sandbox'), $json('readable'), $json('fields')]);
    $is('and not written', [409, 'unreadable'], [$ask($full, 'PUT', '/sandbox', ['sum' => $json('sum'), 'values' => ['a' => 1]]), $json('stop')]);
    $files->putContent('/.cache/Server/Muldraugh_SandboxVars.lua', $lua);

    // People
    $is('people', 200, $ask($full, 'GET', '/people'));
    $is('accounts', [5, 'admin', 2], [count($json('accounts')), $json('accounts.0.level'), count($json('bans'))]);
    $is('no password hashes', false, str_contains((string) $last->getContent(), 'HASHED'));
    $is('kick', 200, $ask($full, 'POST', '/people', ['do' => 'kick', 'name' => 'Mara', 'reason' => "bad\n\"quit\""]));
    $is('the server answers', true, str_contains(implode(' ', $json('answer')), 'kicked'));
    $is('reason cannot break out', true, in_array('kickuser "Mara" -r "bad quit "', $told(), true) || in_array('kickuser "Mara" -r "bad quit"', $told(), true));
    $is('add', 200, $ask($full, 'POST', '/people', ['do' => 'add', 'name' => 'Newcomer', 'password' => 'S3cret-pw']));
    $is('password not sent back', false, str_contains((string) $last->getContent(), 'S3cret-pw'));
    $is('level', 200, $ask($full, 'POST', '/people', ['do' => 'level', 'name' => 'Newcomer', 'level' => 'moderator']));
    $is('unban', 200, $ask($full, 'POST', '/people', ['do' => 'unban', 'name' => 'Griefer42']));
    $is('unban id', 200, $ask($full, 'POST', '/people', ['do' => 'unbanid', 'steamid' => '76561198000000099']));
    sleep(1);
    $ask($full, 'GET', '/people');
    $is('lists after', [6, 'moderator', 0], [count($json('accounts')), collect($json('accounts'))->firstWhere('name', 'Newcomer')['level'], count($json('bans'))]);
    foreach ([['do' => 'kick', 'name' => "a\" \"b"], ['do' => 'kick', 'name' => "Mara\nquit"], ['do' => 'kick', 'name' => 'x\\'], ['do' => 'level', 'name' => 'Mara', 'level' => 'god'], ['do' => 'banid', 'steamid' => '1; quit'], ['do' => 'add', 'name' => 'x', 'password' => 'a b'], ['do' => 'quit', 'name' => 'x']] as $n => $bad) {
        $is("bad command $n", 422, $ask($full, 'POST', '/people', $bad));
    }
    $is('nothing but the known commands', [], array_values(array_filter($told(), fn (string $line): bool => preg_match('/^(players|save|quit|servermsg|kickuser|banuser|unbanuser|banid|unbanid|setaccesslevel|adduser|removeuserfromwhitelist)\b/', $line) !== 1)));

    // Messages and restarts
    $is('announce', 200, $ask($full, 'POST', '/announce', ['text' => "Loot night \"now\"\nquit"]));
    $is('one command', true, in_array("servermsg \"Loot night 'now' quit\"", $told(), true));
    $is('restart', 200, $ask($full, 'POST', '/restart', ['minutes' => 5, 'message' => 'Back in {minutes} minutes']));
    $is('warned at once', true, in_array('servermsg "Back in 5 minutes"', $told(), true));
    $is('call off', [200, null], [$ask($full, 'DELETE', '/restart'), $json('at')]);
    $ask($full, 'POST', '/restart', ['minutes' => 1]);
    Plan::query()->where('server_id', $server->id)->update(['at' => time()]);
    $count = count(array_keys($told(), 'save', true));
    Watch::tick();
    $is('saved before restarting', $count + 1, count(array_keys($told(), 'save', true)));
    $is('plan cleared', null, Plan::query()->where('server_id', $server->id)->value('at'));
    $is('restarted and back', true, $until(fn (): bool => in_array('quit', $told(), true) && $state() === 'running', 60));
    $is('and written down', true, \Pterodactyl\Models\ActivityLog::query()->where('event', 'server:zomboidtools.restarted_hand')->where('timestamp', '>', now()->subMinutes(5))->exists());

    // A mod is updated at Steam
    $steam();
    $is('watch on', [200, true], [$ask($full, 'PUT', '/watch', ['watch' => true, 'delay' => 10]), $json('watch')]);
    Watch::tick();
    $is('nothing newer, nothing planned', null, Plan::query()->where('server_id', $server->id)->value('at'));
    $steam(1800000000);
    Plan::query()->where('server_id', $server->id)->update(['checked_at' => 0]);
    Watch::tick();
    $plan = Plan::query()->where('server_id', $server->id)->first();
    $is('planned for the update', [true, 'mods'], [$plan->at > time() + 500, $plan->reason]);
    $ask($full, 'GET', '/mods');
    $plan->calm();
    $plan->checked_at = 0;
    $plan->save();
    $steam(1800000000);
    Watch::tick();
    $is('once for each update', null, Plan::query()->where('server_id', $server->id)->value('at'));
    \Plans\Plans::$limits = ['watch' => false];
    $ask($full, 'PUT', '/watch', ['watch' => false, 'delay' => 10]);
    $is('not included', [409, 'plan'], [$ask($full, 'PUT', '/watch', ['watch' => true, 'delay' => 10]), $json('stop')]);
    \Plans\Plans::$limits = [];
    $ask($full, 'PUT', '/watch', ['watch' => true, 'delay' => 10]);
    \Pterodactyl\Models\Subuser::query()->where('user_id', $full->id)->update(['permissions' => ['websocket.connect']]);
    Plan::query()->where('server_id', $server->id)->update(['checked_at' => 0]);
    Watch::tick();
    $is('switched off when the right is gone', [false, 'rights'], [Plan::query()->where('server_id', $server->id)->first()->watch, Plan::query()->where('server_id', $server->id)->value('note')]);
    \Pterodactyl\Models\Subuser::query()->where('user_id', $full->id)->update(['permissions' => ['websocket.connect', ...$all]]);

    // World
    $is('not while running', [409, 'running'], [$ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]), $json('stop')]);
    $power('stop');
    $ask($full, 'GET', '/world');
    $is('parts', ['zombies' => 1, 'map' => 2, 'vehicles' => 1, 'characters' => 1, 'world' => 1, 'accounts' => 1], array_column($json('parts'), 'count', 'id'));
    $save = '/.cache/Saves/Multiplayer/Muldraugh';
    $whole = $names($save);
    $zpop = $files->getContent("$save/zpop/zpop_0_0.bin");
    $is('reset zombies', 200, $ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]));
    $is('only zombies gone', array_values(array_diff($whole, ['zpop'])), $names($save));
    $copy = $json('copies.0.id');
    $is('put back', 200, $ask($full, 'POST', "/world/copies/$copy"));
    $is('all there again', $whole, $names($save));
    $is('byte for byte', $zpop, $files->getContent("$save/zpop/zpop_0_0.bin"));
    $is('whole world', 200, $ask($full, 'POST', '/world/reset', ['parts' => ['world', 'zombies']]));
    $is('world gone', [], $names($save));
    $copy = $json('copies.0.id');
    $is('accounts stay', ['Muldraugh.db'], $names('/.cache/db'));
    $power('start');
    $is('a new world', true, in_array('map_t.bin', $names($save), true));
    $is('no way back while running', [409, 'running'], [$ask($full, 'POST', "/world/copies/$copy"), $json('stop')]);
    $power('stop');
    $is('back over the new one', 200, $ask($full, 'POST', "/world/copies/$copy"));
    $is('the new world is kept as a copy', 1, count($json('copies')));
    $is('old world back', $zpop, $files->getContent("$save/zpop/zpop_0_0.bin"));
    $copy = $json('copies.0.id');
    $is('delete copy', [200, []], [$ask($full, 'DELETE', "/world/copies/$copy"), $json('copies')]);
    $is('copy that is not there', [404, 'no_copy'], [$ask($full, 'DELETE', "/world/copies/$copy"), $json('stop')]);
    $is('bad parts', 422, $ask($full, 'POST', '/world/reset', ['parts' => ['../..']]));

    // Two changes within one second: undo takes the last one.
    $put = function (array $mods) use (&$ask, $json, $full): int {
        $ask($full, 'GET', '/mods');

        return $ask($full, 'PUT', '/mods', ['sum' => $json('sum'), 'items' => $json('lists.items'), 'mods' => $mods, 'maps' => $json('lists.maps')]);
    };
    $steam();
    $files->putContent('/.cache/Server/Muldraugh.ini', str_replace('Password=', 'Password=join-secret', $files->getContent('/.cache/Server/Muldraugh.ini')));
    $files->putContent('/.zomboidtools/history/ini-20200101-000000-1234.bak', "RCONPassword=old-secret\nPassword=join-secret\nMods=Old\nWorkshopItems=1\nMap=Muldraugh, KY\n");
    $put(['A']);
    $put(['B']);
    $put(['C']);
    $is('undo after quick saves', [200, ['B']], [$ask($full, 'POST', '/mods/undo'), $json('lists.mods')]);
    $history = collect($files->getDirectory('/.zomboidtools/history'))->pluck('name')->filter(fn (string $name): bool => ! str_starts_with($name, 'sandbox'))->values();
    $all = $history->map(fn (string $name): string => $files->getContent("/.zomboidtools/history/$name"))->implode("\n");
    $is('no password in any copy', [false, false, true], [str_contains($all, 'secret'), $history->contains(fn (string $name): bool => str_starts_with($name, 'ini-')), str_contains($all, 'Mods=Old')]);
    $is('the settings file keeps its own', true, str_contains($files->getContent('/.cache/Server/Muldraugh.ini'), 'Password=join-secret'));

    // What the players read is what the page showed, in the language of the person.
    $power('start');
    $full->forceFill(['language' => 'ar'])->save();
    $ask($full, 'POST', '/restart', ['minutes' => 5, 'message' => '']);
    $is('default warning in Arabic', true, in_array('servermsg "'.str_replace('{minutes}', '5', trans('ext-zomboidtools::ui.restarts.message_default', [], 'ar')).'"', $told(), true));
    $ask($full, 'DELETE', '/restart');
    $is('call off in Arabic', true, in_array('servermsg "'.trans('ext-zomboidtools::ui.restarts.called_off', [], 'ar').'"', $told(), true));
    $is('really Arabic', 1, preg_match('/\p{Arabic}/u', implode('', $told())));
    $full->forceFill(['language' => 'en'])->save();

    // Called off while the worker is on its way: no restart.
    $ask($full, 'POST', '/restart', ['minutes' => 1]);
    Plan::query()->where('server_id', $server->id)->update(['at' => time() + 5]);
    $stale = Plan::query()->where('server_id', $server->id)->firstOrFail();
    $ask($full, 'DELETE', '/restart');
    $quits = count(array_keys($told(), 'quit', true));
    Watch::one($stale);
    sleep(4);
    $is('a cancelled restart never happens', [$quits, 'running'], [count(array_keys($told(), 'quit', true)), $state()]);

    // Told through Zrzur, and written in words.
    // The extension only talks to Zrzur Bot where the panel has it; most panels do not.
    if (app(\Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled()->has('zrzurbot')) {
        $is('Zrzur heard', true, in_array('event restart_coming', \ZrzurBot\Hand::$told, true) && in_array('event reset_done', \ZrzurBot\Hand::$told, true));
    } else {
        echo "skipped: 'Zrzur heard', this panel has no Zrzur Bot\n";
    }
    $events = \Illuminate\Support\Facades\DB::table('activity_logs')->where('event', 'like', 'server:zomboidtools.%')->where('timestamp', '>=', now()->subHour())->distinct()->pluck('event')->all();
    $is('one word per thing', [], array_values(array_diff(['server:zomboidtools.people_kick', 'server:zomboidtools.people_add', 'server:zomboidtools.reset_zombies', 'server:zomboidtools.reset_world', 'server:zomboidtools.restarted_hand'], $events)));
    $unsaid = [];
    foreach ($events as $event) {
        foreach (['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'] as $language) {
            $key = 'activity.server.zomboidtools.'.explode('.', $event, 2)[1];
            $sentence = (string) trans($key, [], $language);
            ($sentence === $key || preg_match('/:(do|parts|reason)/', $sentence)) && $unsaid[] = "$language $event";
        }
    }
    $is('every entry has its sentence', [], $unsaid);

    // The minute only asks; the work goes to the queue.
    // A dispatcher that only writes down what it is given (the panel has no test tools installed).
    $dispatcher = app(\Illuminate\Contracts\Bus\Dispatcher::class);
    $queued = new class
    {
        /** @var list<string> */
        public array $got = [];

        public function dispatch(object $job): void
        {
            $this->got[] = $job::class;
        }
    };
    $app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $queued);
    Plan::query()->where('server_id', $server->id)->update(['at' => null, 'watch' => false]);
    Watch::tick();
    $is('nothing to do, nothing queued', [], $queued->got);
    Plan::query()->where('server_id', $server->id)->update(['at' => time() + 600]);
    $count = count($told());
    Watch::tick();
    $is('something to do is queued', [\ToolsforProjectZomboid\Check::class], $queued->got);
    $is('asked, not done, in the minute', $count, count($told()));
    $app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
    Plan::query()->where('server_id', $server->id)->update(['at' => null]);

    // Steam being away is not a fault of the extension.
    // Only Steam's address: the node is reached through the same client.
    $client = \Illuminate\Support\Facades\Http::getFacadeRoot();
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
    \Illuminate\Support\Facades\Http::fake(['api.steampowered.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('down')]);
    Cache::forget('zomboidtools:steam:2900000009');
    $is('Steam away', null, \ToolsforProjectZomboid\Steam::details(['2900000009']));
    $is('still enabled', true, app(\Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled()->has('zomboidtools'));
    \Illuminate\Support\Facades\Http::swap($client);

    // Twenty thousand files: the answer comes at once, a killed worker loses nothing.
    (new \ToolsforProjectZomboid\Console($server))->say('makefiles 20000');
    $save = '/.cache/Saves/Multiplayer/Muldraugh';
    $count = fn (string $folder): int => count(array_filter($names($folder), fn (string $name): bool => str_starts_with($name, 'map_') && $name !== 'map_t.bin' && str_ends_with($name, '.bin')));
    $is('made', true, $until(fn (): bool => in_array('Made', array_map(trim(...), Daemon::server($server)->logs(20)), true), 120));
    $power('stop');
    $made = $count($save);
    $is('files there', true, $made >= 20000);
    config(['queue.default' => 'nothing']);
    $from = microtime(true);
    $is('large reset answers', 200, $ask($full, 'POST', '/world/reset', ['parts' => ['map']]));
    printf("request for %d files: %.1f s\n", $made, microtime(true) - $from);
    $move = \ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->firstOrFail();
    $copy = $move->copy;
    $worker = proc_open([PHP_BINARY, __FILE__, 'move', (string) $move->id], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $until(fn (): bool => (int) $move->fresh()?->done >= 1000, 120);
    proc_terminate($worker, 9);
    proc_close($worker);
    sleep(3);
    $done = (int) $move->fresh()?->done;
    $left = $count($save);
    echo "killed after $done moved, $left still in place\n";
    $is('killed half way', true, $left > 0 && $left < $made);
    $move->fresh()->forceFill(['beat' => time() - 200])->save();
    $ask($full, 'GET', '/world');
    $is('says so', [true, 'reset'], [$json('move.stalled'), $json('move.kind')]);
    // The lock of the killed worker runs out after a minute.
    Cache::lock('zomboidtools:files:'.$server->id)->forceRelease();
    $is('no second reset', [409, 'unfinished'], [$ask($full, 'POST', '/world/reset', ['parts' => ['vehicles']]), $json('stop')]);
    $is('the copy cannot be deleted', [409, 'unfinished'], [$ask($full, 'DELETE', "/world/copies/$copy"), $json('stop')]);
    config(['queue.default' => 'sync']);
    $from = microtime(true);
    Watch::tick();
    printf("rest of the move: %.1f s\n", microtime(true) - $from);
    $is('finished by the next minute', [null, 0], [\ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->first(), $count($save)]);
    $is('all in the copy', $made, $count("/.zomboidtools/worlds/$copy$save"));
    $is('page answers', [200, false], [$ask($full, 'GET', '/world'), collect($json('copies'))->firstWhere('id', $copy)['damaged'] ?? null]);
    echo 'memory: ', ini_get('memory_limit'), "\n";
    $is('overview with a large copy', 200, $ask($full, 'GET', '/overview'));
    // The panel's own worker does the large one.
    config(['queue.default' => $real]);
    $from = microtime(true);
    $is('put back 20,000', 200, $ask($full, 'POST', "/world/copies/$copy"));
    printf("put back: %.1f s\n", microtime(true) - $from);
    while (\ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->exists() && microtime(true) - $from < 300) {
        Watch::tick();
        sleep(5);
    }
    $is('all back, copy gone', [$made, false], [$count($save), in_array($copy, $names('/.zomboidtools/worlds'), true)]);

    // The worker takes the last empty folders away after the row is gone.
    $free = fn (): bool => (bool) Cache::lock('zomboidtools:files:'.$server->id, 1)->get(fn (): bool => true);
    $is('the worker lets go', true, $until($free, 90));
    config(['queue.default' => 'sync']);
    $is('overview with 20,000 files', 200, $ask($full, 'GET', '/overview'));

    // Work that only ever kills its worker is not given out for ever.
    config(['queue.default' => 'nothing']);
    $is('zombies again', [200, null], [$ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]), $json('stop')]);
    $move = \ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->firstOrFail();
    $move->forceFill(['tries' => 3])->save();
    (new \ToolsforProjectZomboid\Mover($move->id))->handle();
    $is('given up after three', 'stuck', $move->fresh()->why);
    config(['queue.default' => 'sync']);
    $is('tried again by hand', [200, null], [$ask($full, 'POST', '/world/move'), $json('move')]);
    $is('the zombies back', 200, $ask($full, 'POST', '/world/copies/'.$json('copies.0.id')));

    // Stopped because the server was started: said, and it can be undone.
    config(['queue.default' => 'nothing']);
    $ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]);
    $move = \ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->firstOrFail();
    $power('start');
    (new \ToolsforProjectZomboid\Mover($move->id))->handle();
    $is('stopped by the start', 'running', $move->fresh()->why);
    $power('stop');
    config(['queue.default' => 'sync']);
    $is('go on', [200, null], [$ask($full, 'POST', '/world/move'), $json('move')]);
    $is('the zombies back', 200, $ask($full, 'POST', '/world/copies/'.$json('copies.0.id')));

    // A note nobody can read, and a large note of the first version, hide nothing.
    $ask($full, 'POST', '/world/reset', ['parts' => ['vehicles']]);
    $broken = $json('copies.0.id');
    $ask($full, 'POST', '/world/reset', ['parts' => ['characters']]);
    $old = $json('copies.0.id');
    $files->putContent("/.zomboidtools/worlds/$broken/note.json", '{"at": 1, "pa');
    $files->putContent("/.zomboidtools/worlds/$old/note.json", (string) json_encode(['at' => time(), 'parts' => ['characters'], 'paths' => array_map(fn (int $n): string => ".cache/Saves/Multiplayer/Muldraugh/map_{$n}_{$n}.bin", range(1, 5000))], JSON_PRETTY_PRINT));
    $is('both listed', 200, $ask($full, 'GET', '/world'));
    $copies = collect($json('copies'))->keyBy('id');
    $is('damaged is shown, old is read', [true, false, ['characters']], [$copies[$broken]['damaged'] ?? null, $copies[$old]['damaged'] ?? null, $copies[$old]['parts'] ?? null]);
    $is('put back with a broken note', 200, $ask($full, 'POST', "/world/copies/$broken"));
    $is('put back with an old note', 200, $ask($full, 'POST', "/world/copies/$old"));
    $is('vehicles and characters again', true, in_array('vehicles.db', $names($save), true) && in_array('players.db', $names($save), true));

    // Through the real worker of the panel.
    config(['queue.default' => $real]);
    $is('queued', 200, $ask($full, 'POST', '/world/reset', ['parts' => ['zombies']]));
    $is('the panel\'s own worker does it', true, $until(fn (): bool => ! \ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->exists(), 90));
    config(['queue.default' => 'sync']);
    $is('gone from the world', false, in_array('zpop', $names($save), true));

    // A put-back that finds something new in the way after a stop is not done: it says so, keeps its row and offers the way on.
    $save = '/.cache/Saves/Multiplayer/Muldraugh';
    $move = fn () => \ToolsforProjectZomboid\Move::query()->where('server_id', $server->id)->first();
    $world = fn () => new \ToolsforProjectZomboid\World(new \ToolsforProjectZomboid\ServerFiles($server), \ToolsforProjectZomboid\Place::of($server));
    $clear = function () use (&$server, $move): void {
        $move()?->delete();
        Cache::lock('zomboidtools:files:'.$server->id)->forceRelease();
    };
    $files->putContent("$save/map_t.bin", 'the old world');
    $ask($full, 'POST', '/world/reset', ['parts' => ['world']]);
    $copy = $json('copies.0.id');
    (new \ToolsforProjectZomboid\ServerFiles($server))->folder(ltrim($save, '/'));
    $files->putContent("$save/map_t.bin", 'a world in between');
    config(['queue.default' => 'nothing']);
    $ask($full, 'POST', "/world/copies/$copy");
    $row = $move();
    $world()->move($world()->toBack($row->copy, $row->keep)['away']);
    // The server was started between the two halves and made a world of its own.
    (new \ToolsforProjectZomboid\ServerFiles($server))->folder(ltrim($save, '/'));
    $files->putContent("$save/map_t.bin", 'made by the server');
    config(['queue.default' => 'sync']);
    (new \ToolsforProjectZomboid\Mover($row->id))->handle();
    $is('something in the way is not done', 'in_way', $move()?->why);
    $is('nothing written over', ['made by the server', 'the old world'], [$files->getContent("$save/map_t.bin"), rescue(fn () => $files->getContent("/.zomboidtools/worlds/$copy$save/map_t.bin"), null, false)]);
    $held = count($world()->copies());
    $is('the way on', [200, null], [$ask($full, 'POST', '/world/move'), $json('move')]);
    $is('the old world is back', 'the old world', $files->getContent("$save/map_t.bin"));
    $is('the new one is a copy of its own', true, collect($world()->copies())->contains(fn (array $one): bool => rescue(fn () => $files->getContent("/.zomboidtools/worlds/{$one['id']}$save/map_t.bin"), null, false) === 'made by the server'));
    $clear();

    // A move remembers the world it is for, whatever the server is called later.
    $name = \Pterodactyl\Models\EggVariable::query()->where('egg_id', $egg->id)->firstOrFail();
    $rename = function (string $to) use (&$server, $name): void {
        \Pterodactyl\Models\ServerVariable::query()->updateOrCreate(['server_id' => $server->id, 'variable_id' => $name->id], ['variable_value' => $to]);
        $server = $server->fresh();
    };
    $other = '/.cache/Saves/Multiplayer/Other';
    (new \ToolsforProjectZomboid\ServerFiles($server))->folder(ltrim($other, '/'));
    $both = function (string $folder) use ($files): void {
        $files->putContent("$folder/players.db", "players of $folder");
        $files->putContent("$folder/vehicles.db", "vehicles of $folder");
    };
    $halfway = function (string $why = 'node') use ($ask, $full, $move, $world, $both, $save): \ToolsforProjectZomboid\Move {
        $both($save);
        config(['queue.default' => 'nothing']);
        $ask($full, 'POST', '/world/reset', ['parts' => ['characters', 'vehicles']]);
        $row = $move();
        $world()->move([$world()->toReset($row->parts, $row->copy)[0]]);
        $row->forceFill(['why' => $why])->save();
        config(['queue.default' => 'sync']);

        return $row;
    };
    $both($other);
    $halfway();
    $rename('Other');
    $is('goes on after a new name', [200, null], [$ask($full, 'POST', '/world/move'), $json('move')]);
    $is('the other world is left alone', true, in_array('players.db', $names($other), true) && in_array('vehicles.db', $names($other), true));
    $is('the world it was for is done', false, in_array('players.db', $names($save), true) || in_array('vehicles.db', $names($save), true));
    $clear();
    $rename('Muldraugh');
    // A row of an earlier version has no folder: it goes on only where the copy tells which world it is.
    $row = $halfway();
    \Illuminate\Support\Facades\DB::table('zomboidtools_moves')->where('id', $row->id)->update(['folder' => null]);
    $rename('Other');
    $is('an old row that cannot be told', [409, 'folder'], [$ask($full, 'POST', '/world/move'), $json('stop')]);
    $is('and nothing moves', [true, true], [$move() !== null, in_array('players.db', $names($other), true)]);
    $rename('Muldraugh');
    $is('an old row that can be told', [200, null], [$ask($full, 'POST', '/world/move'), $json('move')]);
    $clear();

    // "Put back" of a reset that stopped forgets it only once the way back has begun.
    $halfway('running');
    $files->putContent("$save/players.db", 'made anew');
    $files->putContent('/big.bin', str_repeat('x', 3 * 1024 * 1024));
    $server->forceFill(['disk' => 1])->save();
    Daemon::server($server)->sync();
    sleep(3);
    $is('a full disk refuses', true, $ask($full, 'DELETE', '/world/move') >= 400);
    $is('and the stop is still known', ['reset', 'running'], [$move()?->kind, $move()?->why]);
    $server->forceFill(['disk' => 500])->save();
    Daemon::server($server)->sync();
    $server = $server->fresh();
    Daemon::server($server)->files()->deleteFiles('/', ['big.bin']);
    $is('with room again it goes back', [200, null], [$ask($full, 'DELETE', '/world/move'), $json('move')]);
    $is('the old players are back', 'players of '.$save, $files->getContent("$save/players.db"));
    $clear();

    // While the server is suspended, installed or moved to another node, nothing of it moves, and the move waits.
    $both($save);
    config(['queue.default' => 'nothing']);
    $ask($full, 'POST', '/world/reset', ['parts' => ['characters']]);
    $row = $move();
    config(['queue.default' => 'sync']);
    $waits = function (string $what) use ($is, $move, $names, $save, $row): void {
        (new \ToolsforProjectZomboid\Mover($row->id))->handle();
        $is("waits while $what", [true, null, 0, true], [$move() !== null, $move()?->why, (int) $move()?->tries, in_array('players.db', $names($save), true)]);
    };
    foreach (['suspended', 'installing'] as $status) {
        $server->forceFill(['status' => $status])->save();
        $waits($status);
    }
    $server->forceFill(['status' => null])->save();
    $transfer = \Pterodactyl\Models\ServerTransfer::query()->forceCreate(['server_id' => $server->id, 'old_node' => $server->node_id, 'new_node' => $server->node_id, 'old_allocation' => $server->allocation_id, 'new_allocation' => $server->allocation_id]);
    $waits('in transfer');
    $transfer->delete();
    $server = $server->fresh();
    (new \ToolsforProjectZomboid\Mover($row->id))->handle();
    $is('goes on afterwards', [null, false], [$move(), in_array('players.db', $names($save), true)]);
    $clear();

    // What the owner does while Steam is asked counts.
    $client = \Illuminate\Support\Facades\Http::getFacadeRoot();
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
    $during = null;
    \Illuminate\Support\Facades\Http::fake(['api.steampowered.com/*' => function () use (&$during) {
        [$do, $during] = [$during, null];
        $do && $do();

        return \Illuminate\Support\Facades\Http::response(['response' => ['publishedfiledetails' => [['publishedfileid' => '2900000002', 'result' => 1, 'consumer_app_id' => 108600, 'title' => 't', 'time_updated' => 1900000000]]]]);
    }]);
    $files->putContent('/.cache/Server/Muldraugh.ini', "WorkshopItems=2900000002\nMods=\nMap=Muldraugh, KY\n");
    $power('start');
    foreach (['switched off' => [fn () => $ask($full, 'PUT', '/watch', ['watch' => false, 'delay' => 10]), [false, null, null]], 'a restart by hand' => [fn () => $ask($full, 'POST', '/restart', ['minutes' => 30]), [true, 'hand', 30]]] as $what => [$owner, $want]) {
        Plan::query()->where('server_id', $server->id)->delete();
        Cache::forget('zomboidtools:steam:2900000002');
        $ask($full, 'PUT', '/watch', ['watch' => true, 'delay' => 1]);
        $during = $owner;
        Watch::one(Plan::query()->where('server_id', $server->id)->firstOrFail());
        $plan = Plan::query()->where('server_id', $server->id)->firstOrFail();
        $is("while Steam is asked: $what", $want, [$plan->watch, $plan->reason, $plan->at === null ? null : (int) ceil(($plan->at - time()) / 60)]);
    }
    Plan::query()->where('server_id', $server->id)->delete();
    Cache::forget('zomboidtools:steam:2900000002');
    \Illuminate\Support\Facades\Http::swap($client);
    $power('stop');

    // A word in the sandbox file can be emptied and keeps its edges; it is still checked.
    $sandbox = '/.cache/Server/Muldraugh_SandboxVars.lua';
    $text = "SandboxVars = {\n    WorldItemRemovalList = \"Base.Hat\",\n}\n";
    foreach (['' => [200, '""'], ' a ' => [200, '" a "'], "a\nb" => [422, '"Base.Hat"']] as $value => [$code, $written]) {
        $files->putContent($sandbox, $text);
        $is('sandbox word '.json_encode($value), [$code, str_replace('"Base.Hat"', $written, $text)], [$ask($full, 'PUT', '/sandbox', ['sum' => sha1($text), 'values' => ['WorldItemRemovalList' => (string) $value]]), $files->getContent($sandbox)]);
    }

    // A server of another game
    $egg->forceFill(['name' => 'Something else', 'startup' => 'java -jar x.jar'])->save();
    $server->forceFill(['startup' => 'java -jar x.jar'])->save();
    $is('not ours', [200, false, 404], [$ask($full, 'GET', '/here'), $json('fits'), $ask($full, 'GET', '/overview')]);
    $egg->forceFill(['name' => 'Zomboid test egg', 'startup' => 'python pz.py -cachedir=/home/container/.cache -servername "{{SERVER_NAME}}" -game ProjectZomboid'])->save();
    $server->forceFill(['startup' => $egg->startup])->save();

    if (($argv[1] ?? '') === 'keep') {
        // Something to look at: two problems, a safety copy, the server running.
        $power('start');
        $steam(1800000000);
        $ask($full, 'GET', '/mods');
        $ask($full, 'PUT', '/mods', ['sum' => $json('sum'), 'items' => ['2900000001', '2900000002', '2900000003'], 'mods' => ['RiverTown', 'RiverLib', 'Ghost'], 'maps' => ['Muldraugh, KY']]);
        $steam(1800000000);
    }
} catch (\Throwable $problem) {
    echo $problem, "\n";
    $wrong++;
}
if (($argv[1] ?? '') !== 'keep') {
    $clean();
}
echo $wrong === 0 ? "All $asked right.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
