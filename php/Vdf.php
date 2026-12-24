<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

/** The text form in which Steam writes what it has downloaded (appworkshop_108600.acf). */
final class Vdf
{
    /** @return array<string, int> Workshop id => when the downloaded copy was made (Unix time) */
    public static function installed(string $text): array
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([{}])/', $text, $all, PREG_SET_ORDER);
        $path = [];
        $key = null;
        $found = [];
        foreach ($all as $token) {
            if (($token[2] ?? '') === '{') {
                $path[] = $key ?? '';
                $key = null;
            } elseif (($token[2] ?? '') === '}') {
                array_pop($path);
                $key = null;
            } elseif ($key === null) {
                $key = $token[1];
            } else {
                if (strcasecmp($key, 'timeupdated') === 0 && count($path) === 3 && strcasecmp($path[1], 'WorkshopItemsInstalled') === 0) {
                    $found[$path[2]] = (int) $token[1];
                }
                $key = null;
            }
        }

        return $found;
    }
}
