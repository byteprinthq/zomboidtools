<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Throwable;

/** Every minute: warns and restarts when it is time. Every ten minutes: has a mod been updated? */
final class Watch
{
    private const int EVERY = 600;

    /** Asked before anything runs: is a restart planned, are mods watched and due, or did a piece of work lose its worker? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Plan::query()->whereNotNull('at')->orWhere(fn ($query) => $query->where('watch', true)->where('checked_at', '<=', time() - self::EVERY))->exists()
            || Move::query()->whereNull('why')->where('beat', '<', time() - Move::QUIET)->exists(), false, false);
    }

    /** Runs inside the scheduler: only asks what there is to do and hands it to the queue. */
    public static function tick(): void
    {
        try {
            $plans = Plan::query()->whereNotNull('at')->orWhere(fn ($query) => $query->where('watch', true)->where('checked_at', '<=', time() - self::EVERY))->orderBy('checked_at')->limit(200)->pluck('id');
            foreach ($plans as $id) {
                Check::dispatch((int) $id);
            }
            foreach (Move::query()->whereNull('why')->where('beat', '<', time() - Move::QUIET)->limit(50)->pluck('id') as $id) {
                Mover::dispatch((int) $id);
            }
        } catch (Throwable $problem) {
            // During an update or a removal the tables can be missing.
            logger()->warning('zomboidtools: the minute could not be looked at', ['problem' => $problem->getMessage()]);
        }
    }

    /** Words of this extension in the language of one person: what the players read. */
    public static function words(string $key, ?string $language, array $with = []): string
    {
        return (string) trans("ext-zomboidtools::ui.$key", $with, $language ?: 'en');
    }

    public static function coming(Server $server, int $minutes): void
    {
        Zrzur::event('restart_coming', $server, ['server' => $server->name, 'minutes' => $minutes], url("/server/$server->uuidShort/zomboidtools"));
    }

    private static function failed(Server $server, ?\Pterodactyl\Models\User $user): void
    {
        $words = ['server' => $server->name];
        $url = url("/server/$server->uuidShort/zomboidtools");
        Zrzur::event('restart_failed', $server, $words, $url);
        $user === null || Zrzur::person($user, 'restart_failed', $words, $url);
    }

    public static function one(Plan $plan): void
    {
        $server = Server::query()->find($plan->server_id);
        if ($server === null || $server->isSuspended() || $server->status !== null || $server->transfer !== null) {
            return;
        }
        $user = $plan->user();
        // What the person may no longer do by hand does not happen for them by itself either.
        if ($user === null || ! $user->can('ext.zomboidtools.restart', $server) || ! $user->can('control.restart', $server) || ! Place::fits($server)) {
            $plan->calm();
            $plan->forceFill(['watch' => false, 'note' => 'rights'])->save();

            return;
        }
        $plan->at === null ? self::look($server, $plan) : self::count($server, $plan);
    }

    private static function count(Server $server, Plan $plan): void
    {
        $console = new Console($server);
        $at = (int) $plan->at;
        $left = $at - time();
        $running = $console->state() === 'running';
        $language = $plan->user()?->language;
        if ($left > 20) {
            $minutes = (int) ceil($left / 60);
            $said = $plan->said ?? [];
            $now = array_values(array_filter(Plan::WARNINGS, fn (int $one): bool => $minutes <= $one && ! in_array($one, $said, true)));
            // Asked again just before speaking: a restart that was called off a moment ago is not announced.
            if ($now !== [] && $running && self::still($plan, $at)) {
                $console->say(self::message($plan->message, $minutes, $language));
                Plan::query()->whereKey($plan->id)->where('at', $at)->update(['said' => json_encode([...$said, ...$now])]);
            }

            return;
        }
        $reason = $plan->reason ?? 'hand';
        // A server that is off stays off, and a restart the panel slept through is not made hours later.
        if (! $running || $left < -900) {
            self::claim($plan, $at, 'skipped') && self::failed($server, $plan->user());

            return;
        }
        if (! self::still($plan, $at)) {
            return;
        }
        $console->say('save');
        sleep(3);
        // The last question, right before the power call, and the answer is taken in the same step.
        if (! self::claim($plan, $at, null)) {
            return;
        }
        try {
            app(SendsServerPower::class)->send($server, 'restart');
        } catch (Throwable $problem) {
            logger()->warning('zomboidtools: a restart could not be sent', ['server' => $server->uuid, 'problem' => $problem->getMessage()]);
            Plan::query()->whereKey($plan->id)->update(['note' => 'failed']);
            self::failed($server, $plan->user());

            return;
        }
        Activity::event($reason === 'mods' ? 'server:zomboidtools.restarted_mods' : 'server:zomboidtools.restarted_hand')->subject($server)->log();
    }

    private static function still(Plan $plan, int $at): bool
    {
        return Plan::query()->whereKey($plan->id)->where('at', $at)->exists();
    }

    /** Takes the planned restart off the list, if it is still the one that was read. */
    private static function claim(Plan $plan, int $at, ?string $note): bool
    {
        return Plan::query()->whereKey($plan->id)->where('at', $at)->update(['at' => null, 'reason' => null, 'said' => null, 'note' => $note]) === 1;
    }

    private static function look(Server $server, Plan $plan): void
    {
        $plan->checked_at = time();
        $plan->save();
        if (! Allowed::open($server) || Allowed::limit($server, 'watch', true) === false) {
            return;
        }
        $newer = self::newer($server);
        if ($newer === null) {
            return;
        }
        $acted = $plan->acted ?? [];
        // Once for each update: a download that fails must not restart the server for ever.
        $fresh = array_filter($newer, fn (int $at, int|string $id): bool => ($acted[$id] ?? 0) < $at, ARRAY_FILTER_USE_BOTH);
        if ($fresh === [] || (new Console($server))->state() !== 'running') {
            return;
        }
        // Steam and the node took their time: the row is read again and held, so that what the owner did meanwhile stands.
        $plan = DB::transaction(function () use ($plan, $newer): ?Plan {
            $now = Plan::query()->lockForUpdate()->find($plan->id);
            if ($now === null || ! $now->watch || $now->at !== null) {
                return null;
            }
            $acted = $now->acted ?? [];
            $fresh = array_filter($newer, fn (int $at, int|string $id): bool => ($acted[$id] ?? 0) < $at, ARRAY_FILTER_USE_BOTH);
            if ($fresh === []) {
                return null;
            }
            $now->plan((int) $now->delay, 'mods');
            $now->acted = array_replace($acted, $fresh);
            $now->note = null;
            $now->save();

            return $now;
        });
        if ($plan === null) {
            return;
        }
        self::coming($server, (int) $plan->delay);
        $user = $plan->user();
        $user === null || Zrzur::person($user, 'restart_coming', ['server' => $server->name, 'minutes' => (int) $plan->delay], url("/server/$server->uuidShort/zomboidtools"));
    }

    /**
     * @return array<string, int>|null Workshop id => time of the update Steam has and the server has not; null: cannot be told
     */
    public static function newer(Server $server): ?array
    {
        $files = new ServerFiles($server);
        $place = Place::of($server);
        $ini = $files->text($place->ini());
        $installed = (new Mods($server, $files, $place))->installed();
        $items = $ini === null ? [] : Mods::lists($ini)['items'];
        $latest = $installed === null ? null : Steam::details($items);
        if ($latest === null) {
            return null;
        }
        $newer = [];
        foreach ($items as $id) {
            if (isset($installed[$id], $latest[$id]) && $latest[$id]['updated'] > $installed[$id]) {
                $newer[$id] = $latest[$id]['updated'];
            }
        }

        return $newer;
    }

    /** The words the owner wrote, with the minutes put in. Quotes cannot end the message early. */
    public static function message(?string $text, int $minutes, ?string $language = null): string
    {
        // Without words of their own, what the page showed them as the message.
        $text = trim((string) $text) !== '' ? (string) $text : self::words('restarts.message_default', $language);

        return self::say(str_replace('{minutes}', (string) $minutes, $text));
    }

    public static function say(string $text): string
    {
        return 'servermsg "'.mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', strtr(mb_scrub($text), ['"' => "'", '\\' => '/']))), 0, 200).'"';
    }
}
