<?php

// Each limit of requests has a counter of its own: one that is used up stops nothing else. Needs a server with the game; changes nothing on it.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
$server = Server::query()->where('startup', 'like', '%zomboid%')->first();
$user = User::query()->where('root_admin', true)->first();
if ($server === null || $user === null) {
    exit("no server with the game here\n");
}
$ask = function (string $path) use ($app, $kernel, $server, $user): int {
    $app->forgetScopedInstances();
    $request = Request::create("/api/client/servers/$server->uuid/extensions/zomboidtools$path", 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: '{}');
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($user->fresh());

    return $kernel->handle($request)->getStatusCode();
};
$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
// Sent without what they need, so that nothing happens: 422 says that the request came through.
$is('thirty five times people', [422], array_values(array_unique(array_map(fn () => $ask('/people'), range(1, 35)))));
$is('the thirty of mods are not touched by that', 422, $ask('/mods/look'));
$is('nor the twenty messages', [422], array_values(array_unique(array_map(fn () => $ask('/announce'), range(1, 20)))));
$is('one more is too many', 429, $ask('/announce'));
$is('people still answer', 422, $ask('/people'));
$is('mods still answer', 422, $ask('/mods/look'));
echo $wrong === 0 ? "All $asked right.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
