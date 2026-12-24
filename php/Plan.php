<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The planned restart of one server, and whether it restarts by itself when a mod was updated.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property bool $watch
 * @property int $delay minutes of warning before a restart for an update
 * @property string|null $message
 * @property int|null $at Unix time of the planned restart
 * @property string|null $reason hand or mods
 * @property list<int>|null $said the warnings already given
 * @property array<string, int>|null $acted Workshop id => the update a restart was already made for
 * @property string|null $note why it was switched off
 * @property int $checked_at
 */
final class Plan extends Model
{
    /** Minutes before a restart at which the people in the game are told. */
    public const array WARNINGS = [30, 15, 10, 5, 1];

    protected $table = 'zomboidtools_servers';

    protected $guarded = [];

    public $timestamps = false;

    protected $attributes = ['watch' => false, 'delay' => 10, 'checked_at' => 0];

    protected function casts(): array
    {
        return ['watch' => 'boolean', 'said' => 'array', 'acted' => 'array'];
    }

    public static function of(Server $server): self
    {
        return self::query()->firstOrNew(['server_id' => $server->id]);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    public function plan(int $minutes, string $reason): void
    {
        $this->at = time() + $minutes * 60;
        $this->reason = $reason;
        // Warnings that lie before now are not said at all.
        $this->said = array_values(array_filter(self::WARNINGS, fn (int $one): bool => $one > $minutes));
    }

    public function calm(): void
    {
        $this->at = $this->reason = $this->said = null;
    }

    public function shown(): array
    {
        return ['watch' => (bool) $this->watch, 'delay' => (int) $this->delay, 'message' => $this->message ?? '', 'at' => $this->at === null ? null : (int) $this->at,
            'reason' => $this->reason, 'note' => $this->note, 'checked' => (int) $this->checked_at ?: null];
    }
}
