<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Throwable;

/** What Steam says about Workshop items, without a key. Only the numbers of the items leave the panel. */
final class Steam
{
    private const string URL = 'https://api.steampowered.com/ISteamRemoteStorage/';

    private const int GAME = 108600;

    public static function on(): bool
    {
        return (bool) (new ExtensionSettings('zomboidtools')->get('steam') ?? true);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{title: string, updated: int, mods: list<string>, maps: list<string>}>|null null: Steam did not answer or is switched off
     */
    public static function details(array $ids): ?array
    {
        if (! self::on()) {
            return null;
        }
        $known = [];
        $ask = [];
        foreach (array_unique($ids) as $id) {
            $had = Cache::get("zomboidtools:steam:$id");
            $had === null ? $ask[] = (string) $id : $known[$id] = $had;
        }
        foreach (array_chunk($ask, 100) as $some) {
            $form = ['itemcount' => count($some)];
            foreach ($some as $place => $id) {
                $form["publishedfileids[$place]"] = $id;
            }
            $answer = self::post('GetPublishedFileDetails/v1/', $form);
            if ($answer === null) {
                return null;
            }
            foreach ((array) ($answer['publishedfiledetails'] ?? []) as $item) {
                $id = (string) ($item['publishedfileid'] ?? '');
                if (! in_array($id, $some, true)) {
                    continue;
                }
                $mine = (int) ($item['result'] ?? 0) === 1 && (int) ($item['consumer_app_id'] ?? 0) === self::GAME;
                $text = (string) ($item['description'] ?? '');
                $known[$id] = [
                    // An empty title: Steam does not know it, or it belongs to another game.
                    'title' => $mine ? mb_substr(mb_scrub((string) ($item['title'] ?? '')), 0, 200) : '',
                    'updated' => $mine ? (int) ($item['time_updated'] ?? 0) : 0,
                    'mods' => self::said($text, 'Mod\s*ID'),
                    'maps' => self::said($text, 'Map\s*Folder'),
                ];
                Cache::put("zomboidtools:steam:$id", $known[$id], 600);
            }
        }

        return $known;
    }

    /** @return list<string> the items of a collection, or nothing when it is none */
    public static function collection(string $id): array
    {
        $answer = self::on() ? self::post('GetCollectionDetails/v1/', ['collectioncount' => 1, 'publishedfileids[0]' => $id]) : null;
        $children = (array) ($answer['collectiondetails'][0]['children'] ?? []);

        return array_values(array_filter(array_map(
            fn (mixed $child): string => (int) ($child['filetype'] ?? 0) === 0 ? (string) ($child['publishedfileid'] ?? '') : '',
            array_slice($children, 0, 500),
        ), fn (string $one): bool => ctype_digit($one)));
    }

    /**
     * The "Mod ID: x" lines authors write into a description. A hint, not a fact: the downloaded files decide.
     *
     * @return list<string>
     */
    public static function said(string $description, string $label): array
    {
        preg_match_all('/'.$label.'\s*:\s*(?:\[\/?[a-z]+[^\]]*\])*\s*([^\r\n\[\];=]{1,80})/iu', mb_scrub($description), $found);

        return array_slice(array_values(array_unique(array_filter(array_map(trim(...), $found[1])))), 0, 20);
    }

    /** @param array<string, string|int> $form */
    private static function post(string $path, array $form): ?array
    {
        try {
            $answer = Outside::to(self::URL.$path, 8)->asForm()->post(self::URL.$path, $form);

            return $answer->successful() && strlen($answer->body()) < 8_000_000 ? (array) ($answer->json('response') ?? []) : null;
        } catch (Throwable $problem) {
            // Steam being away is not a fault of this extension, so the panel must not count it as one.
            logger()->warning('zomboidtools: Steam did not answer', ['problem' => $problem->getMessage()]);

            return null;
        }
    }
}
