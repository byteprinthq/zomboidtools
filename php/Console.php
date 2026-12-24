<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** Says something to the server and listens for what it prints. */
final readonly class Console
{
    private const int LINES = 100;

    public function __construct(private Server $server) {}

    public function state(): string
    {
        $details = (array) json_decode((string) json_encode(Daemon::server($this->server)->details()), true);
        $state = $details['state'] ?? null;
        // Files of the world move only while it is off, so no answer never counts as off.
        throw_unless(is_string($state) && $state !== '', \RuntimeException::class, 'The node did not say how the server is.');

        return $state;
    }

    public function say(string $command): void
    {
        // A line break would be a second command, whoever put it there.
        throw_if(preg_match('/[\x00-\x1f\x7f]/', $command) === 1, new Refused('value', 422));
        try {
            Daemon::server($this->server)->commands($command);
        } catch (DaemonConnectionException $problem) {
            throw $problem->getStatusCode() === 502 ? new Refused('offline') : $problem;
        }
    }

    /**
     * Sends a command and gives back what appeared in the console after it, so that a person reads the server's own answer.
     *
     * @return list<string>
     */
    public function tell(string $command, int $seconds = 4): array
    {
        return $this->locked(function () use ($command, $seconds): array {
            $before = $this->lines();
            $this->say($command);
            $until = microtime(true) + $seconds;
            $new = [];
            do {
                usleep(400_000);
                $found = self::fresh($before, $this->lines());
                $done = $found !== [] && count($found) === count($new);
                $new = $found;
            } while (! $done && microtime(true) < $until);

            return array_slice($new, -8);
        });
    }

    /** @return list<string>|null the names of who is on; null: the answer was not understood */
    public function players(): ?array
    {
        return $this->locked(function (): ?array {
            $before = $this->lines();
            $this->say('players');
            $until = microtime(true) + 6;
            do {
                usleep(400_000);
                $found = self::names(self::fresh($before, $this->lines()));
            } while ($found === null && microtime(true) < $until);
            // A quiet server whose last lines are all the same answer: nothing looks new though it is.
            $after = $this->lines();

            return $found ?? ($after === $before ? self::names($after) : null);
        });
    }

    /**
     * "Players connected (2): " and then one "-name" line for each.
     *
     * @param  list<string>  $lines
     * @return list<string>|null
     */
    public static function names(array $lines): ?array
    {
        for ($start = count($lines) - 1; $start >= 0; $start--) {
            if (preg_match('/Players connected \((\d+)\)/', $lines[$start], $found) !== 1) {
                continue;
            }
            $names = [];
            for ($at = $start + 1; count($names) < (int) $found[1] && isset($lines[$at]); $at++) {
                // Other lines of the log may come between; only lines that are a dash and a name count.
                if (preg_match('/^(?:.*?> )?-(.{1,64})$/u', rtrim($lines[$at]), $one) === 1) {
                    $names[] = trim($one[1]);
                }
            }

            return count($names) === (int) $found[1] ? $names : null;
        }

        return null;
    }

    /**
     * The lines of the second look that were not in the first.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string>
     */
    public static function fresh(array $before, array $after): array
    {
        for ($shift = 0; $shift < count($before); $shift++) {
            $kept = count($before) - $shift;
            if ($kept <= count($after) && array_slice($before, $shift) === array_slice($after, 0, $kept)) {
                return array_slice($after, $kept);
            }
        }

        return $after;
    }

    private function locked(\Closure $work): mixed
    {
        return Cache::lock('zomboidtools:console:'.$this->server->id, 20)->block(15, $work);
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_values(array_map(
            fn (mixed $line): string => mb_scrub((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f]/', '', (string) $line)),
            Daemon::server($this->server)->logs(self::LINES),
        ));
    }
}
