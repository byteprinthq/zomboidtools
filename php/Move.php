<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * A reset, or putting a copy back, that is under way. The row is there until everything has moved: as long as it is, the page says
 * that the world is not whole.
 *
 * @property int $id
 * @property int $server_id
 * @property string $kind reset or back
 * @property string $copy the safety copy that is filled (reset) or emptied (back)
 * @property string|null $keep the new copy for what stood in the way of putting back
 * @property int $done
 * @property int $total
 * @property string|null $why it stopped: running (the server was started), node, stuck, in_way (something new stands where the old
 *                            files belong) or folder (which world it is for cannot be told)
 * @property string|null $folder the save folder it is for; rows of an earlier version have none
 * @property int $tries starts since the last step done
 * @property int $beat Unix time of the last sign of life
 * @property list<string> $parts
 */
final class Move extends Model
{
    /** Longer without a sign of life: the worker was stopped, so the work is given out again. */
    public const int QUIET = 90;

    protected $table = 'zomboidtools_moves';

    protected $guarded = [];

    public $timestamps = false;

    protected $attributes = ['done' => 0, 'total' => 0, 'beat' => 0, 'tries' => 0];

    protected function casts(): array
    {
        return ['parts' => 'array'];
    }

    /**
     * The world this move is for, whatever the server is called by now. A row without it goes on only where its copy shows that it
     * is the world of today's name.
     */
    public function place(Server $server): ?Place
    {
        if ($this->folder !== null) {
            return Place::fromSave($this->folder);
        }
        $place = Place::of($server);
        $world = new World(new ServerFiles($server), $place);
        foreach (array_filter([$this->copy, $this->keep]) as $copy) {
            if ($world->tells($copy)) {
                $this->forceFill(['folder' => $place->save()])->save();

                return $place;
            }
        }

        return null;
    }

    public function shown(): array
    {
        return ['kind' => $this->kind, 'copy' => $this->copy, 'done' => (int) $this->done, 'total' => (int) $this->total, 'why' => $this->why,
            'stalled' => $this->why === null && (int) $this->beat < time() - self::QUIET];
    }
}
