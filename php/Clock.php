<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

/**
 * The time inside the game, from map_t.bin of the save: "GMTM", the version of the world, then big-endian numbers. Read as other
 * save tools read it. A file that looks different gives nothing instead of a wrong date.
 */
final class Clock
{
    /** @return array{day: int, date: string, time: string}|null */
    public static function read(string $bytes): ?array
    {
        if (strlen($bytes) < 40 || ! str_starts_with($bytes, 'GMTM')) {
            return null;
        }
        $whole = fn (int $at): int => unpack('l', strrev(substr($bytes, $at, 4)))[1];
        $hour = unpack('G', substr($bytes, 24, 4))[1];
        [$nights, $day, $month, $year] = [$whole(12), $whole(28) + 1, $whole(32) + 1, $whole(36)];
        if ($nights < 0 || $nights > 1_000_000 || ! is_finite($hour) || $hour < 0 || $hour >= 24 || $year < 1990 || $year > 3000 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return ['day' => $nights + 1, 'date' => sprintf('%04d-%02d-%02d', $year, $month, $day), 'time' => sprintf('%02d:%02d', (int) $hour, (int) floor(($hour - (int) $hour) * 60))];
    }
}
