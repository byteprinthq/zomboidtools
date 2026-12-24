<?php

// A server and an egg of our own on the real panel and a real node, for panel.php. The server is pz.py, which only pretends to be the game.
// Whatever begins with zmbtl-, "Zomboid test" and the settings of this extension are ours and go away at the end.
declare(strict_types=1);

namespace Plans {
    /** A stand-in for the extension Plans: what the test sets, else open and the default of plans.json. */
    final class Plans
    {
        public static bool $open = true;

        /** @var array<string, mixed> */
        public static array $limits = [];

        public static function open(string $extension, mixed $server): bool
        {
            return self::$open;
        }

        public static function limit(string $extension, mixed $server, string $key): mixed
        {
            return self::$limits[$key] ?? ($key === 'mods' ? 0 : true);
        }
    }
}

namespace ZrzurBot {
    /** A stand-in for Zrzur Bot: it only writes down what it was told. */
    final class Hand
    {
        /** @var list<string> */
        public static array $told = [];

        public static function event(string $extension, string $kind, mixed $server, array $facts, ?string $url = null): bool
        {
            self::$told[] = "event $kind";

            return true;
        }

        public static function person(string $extension, mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = "person $kind";

            return true;
        }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Pterodactyl\Contracts\Servers\CreatesServers;
    use Pterodactyl\Contracts\Servers\DeletesServers;
    use Pterodactyl\Facades\Daemon;
    use Pterodactyl\Models\Allocation;
    use Pterodactyl\Models\Egg;
    use Pterodactyl\Models\EggVariable;
    use Pterodactyl\Models\Node;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\Subuser;
    use Pterodactyl\Models\User;

    require '/app/vendor/autoload.php';
    require __DIR__.'/own.php';
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $own = getenv('ZOMBOIDTOOLSX') ?: null;
    // The folder's code may need a column the installed version has not. It is added for this run and taken away again.
    if ($own !== null && ($argv[1] ?? '') !== 'move' && ! Illuminate\Support\Facades\Schema::hasColumn('zomboidtools_moves', 'folder')) {
        (require "$own/database/migrations/2026_12_24_000040_add_zomboidtools_move_folder.php")->up();
        register_shutdown_function(static fn () => Illuminate\Support\Facades\Schema::dropColumns('zomboidtools_moves', ['folder']));
    }
    // Without these a failure outside the tests' own catch ends with code 0, and a panel without a request cannot write the
    // link of the mail that making a subuser sends.
    set_exception_handler(function (Throwable $problem): void {
        echo $problem, "\n";
        exit(1);
    });
    $app->instance('request', Request::create((string) config('app.url')));
    Illuminate\Support\Facades\Notification::fake();
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });

    // Jobs run where they are asked for, unless a test says otherwise.
    // The panel's own worker runs the installed code, so with a folder's code this process does the jobs itself.
    $real = $own === null ? (string) config('queue.default') : 'sync';
    config(['queue.default' => 'sync', 'queue.connections.nothing' => ['driver' => 'null']]);
    if (($argv[1] ?? '') === 'move') {
        // A worker of its own, for panel.php to kill half way.
        config(['queue.default' => 'nothing']);
        (new \ToolsforProjectZomboid\Mover((int) $argv[2]))->handle();
        exit("moved\n");
    }

    $wrong = $asked = 0;
    $is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
        $asked++;
        if ($want !== $got) {
            $wrong++;
            echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
        }
    };
    $last = null;
    $ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server): int {
        $app->forgetScopedInstances();
        $request = Request::create("/api/client/servers/$server->uuid/extensions/zomboidtools$path", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body, JSON_PRESERVE_ZERO_FRACTION));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        if ($user) {
            $app['auth']->guard('web')->setUser($user->fresh());
        }
        $last = $kernel->handle($request);
        if ($last->getStatusCode() >= 500) {
            echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
        }

        return $last->getStatusCode();
    };
    $json = function (?string $key = null) use (&$last): mixed {
        return data_get(json_decode((string) $last->getContent(), true), $key);
    };
    $until = function (callable $good, int $seconds = 40): bool {
        for ($end = time() + $seconds; time() < $end; usleep(500_000)) {
            if ($good()) {
                return true;
            }
        }

        return false;
    };

    $clean = function (): void {
        foreach (Server::query()->where('name', 'Zomboid test')->get() as $old) {
            app(DeletesServers::class)->withForce()->delete($old);
        }
        $egg = Egg::query()->where('name', 'Zomboid test egg')->first();
        if ($egg !== null) {
            EggVariable::query()->where('egg_id', $egg->id)->delete();
            $egg->delete();
        }
        User::query()->where('username', 'like', 'zmbtl-%')->delete();
        Allocation::query()->where('ip_alias', 'zmbtl-test')->delete();
    };
    if (($argv[1] ?? '') === 'clean') {
        $clean();
        exit("Cleaned.\n");
    }
    $clean();

    $admin = User::query()->where('username', 'admin')->firstOrFail();
    $person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "zmbtl-$name", 'email' => "zmbtl-$name@example.test", 'name_first' => 'Zomboid', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
    [$full, $viewer, $stranger] = [$person('full'), $person('viewer'), $person('stranger')];
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    $egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'Zomboid test egg', 'description' => 'A pretended server of the game.', 'docker_images' => ['Test' => '~byteprint-zomboid-test:1'],
        'startup' => 'python pz.py -cachedir=/home/container/.cache -servername "{{SERVER_NAME}}" -game ProjectZomboid', 'script_install' => "#!/bin/bash\n",
        'config_startup' => '{"done": "SERVER STARTED"}', 'config_stop' => 'quit'])->save();
    EggVariable::query()->forceCreate(['egg_id' => $egg->id, 'name' => 'SERVER_NAME', 'description' => '', 'env_variable' => 'SERVER_NAME', 'default_value' => 'Pterodactyl', 'user_viewable' => true, 'user_editable' => true, 'rules' => 'required|string|max:60']);
    // The panels here share one Docker: a port of its own for each, or the second server does not start.
    $spot = Allocation::query()->forceCreate(['node_id' => Server::query()->where('name', 'Survival')->value('node_id') ?? Node::query()->value('id'), 'ip' => '127.0.0.1', 'ip_alias' => 'zmbtl-test', 'port' => 47600 + crc32((string) config('app.url')) % 300]);
    $server = app(CreatesServers::class)->create(['name' => 'Zomboid test', 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-zomboid-test:1', 'startup' => $egg->startup,
        'environment' => ['SERVER_NAME' => 'Muldraugh'], 'memory' => 256, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => $spot->id]);
    $until(fn (): bool => $server->fresh()->status === null, 90);
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $files = Daemon::server($server)->files();
    $files->putContent('/pz.py', (string) file_get_contents(__DIR__.'/pz.py'));
    $state = fn (): string => (string) (json_decode((string) json_encode(Daemon::server($server)->details()), true)['state'] ?? '');
    $power = function (string $signal) use (&$server, $state, $until): void {
        // The node drops a signal that comes while the one before is still being carried out, which a busy computer makes long.
        for ($try = 0; $try < 4; $try++) {
            Daemon::server($server)->power($signal);
            if ($until(fn (): bool => $state() === ($signal === 'start' ? 'running' : 'offline'), 20)) {
                return;
            }
        }
    };
    $told = fn (): array => explode("\n", trim((string) rescue(fn () => $files->getContent('/commands.txt'), '', false)));
    $all = ['control.console', 'control.start', 'control.stop', 'control.restart', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', ...array_map(fn ($r) => "ext.zomboidtools.$r", ['view', 'mods', 'sandbox', 'people', 'world', 'restart'])];
    foreach ([[$full, $all], [$viewer, ['file.read', 'ext.zomboidtools.view']]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
    // What Steam would say, so that the test does not ask it.
    $steam = function (int $trucks = 1700000000): void {
        foreach (['2900000001' => ['River Town with its library', 1700000000], '2900000002' => ['Old Trucks', $trucks]] as $id => [$title, $updated]) {
            Cache::put("zomboidtools:steam:$id", ['title' => $title, 'updated' => $updated, 'mods' => [], 'maps' => []], 900);
        }
    };
}
