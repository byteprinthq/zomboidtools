<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

final class ModsController
{
    use Guards;

    private const array LINES = ['items' => 'WorkshopItems', 'mods' => 'Mods', 'maps' => 'Map'];

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', ...self::READ);
        $files = new ServerFiles($server);
        $place = Place::of($server);
        $ini = $files->text($place->ini());
        if ($ini === null) {
            return new JsonResponse(['ini' => false, 'path' => $place->ini()]);
        }
        $lists = Mods::lists($ini);
        $scan = new Mods($server, $files, $place);
        $seen = $scan->downloaded($lists['items']);
        $installed = $scan->installed();
        $latest = Steam::details($lists['items']);
        $items = [];
        foreach ($lists['items'] as $id) {
            $items[] = ['id' => $id, 'title' => $latest[$id]['title'] ?? '', 'mods' => $seen['items'][$id] ?? null,
                'said' => ($seen['items'][$id] ?? null) === null ? ($latest[$id]['mods'] ?? []) : [],
                'outdated' => isset($installed[$id], $latest[$id]) && $latest[$id]['updated'] > $installed[$id],
                'updated' => ($latest[$id]['updated'] ?? 0) ?: null];
        }
        $checked = Mods::check($lists, $seen);

        return new JsonResponse(['ini' => true, 'path' => $place->ini(), 'sum' => sha1($ini), 'lists' => $lists, 'items' => $items, 'local' => $seen['local'],
            'warnings' => $checked['warnings'], 'repair' => $checked['repair'], 'folder' => $seen['found'], 'partial' => $seen['partial'],
            'steam' => Steam::on() ? ($latest !== null) : null, 'updates' => $installed !== null,
            'limit' => (int) Allowed::limit($server, 'mods', 0), 'history' => $this->history($files, 'mods')]);
    }

    /** What a pasted link, number or collection stands for, before anything is written. */
    public function look(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::READ);
        $text = (string) $request->validate(['text' => ['required', 'string', 'max:20000']])['text'];
        preg_match_all('/(?:[?&]id=|(?<![\w=.\/-]))(\d{6,20})(?![\w.])/', $text, $found);
        $ids = array_slice(array_values(array_unique($found[1])), 0, 200);
        throw_if($ids === [], new Refused('no_id', 422));
        $from = [];
        if (count($ids) === 1 && ($inside = Steam::collection($ids[0])) !== []) {
            $from = $ids;
            $ids = $inside;
        }
        $latest = Steam::details($ids);

        return new JsonResponse(['collection' => $from !== [], 'steam' => Steam::on() ? $latest !== null : null, 'items' => array_map(fn (string $id): array => [
            'id' => $id, 'title' => $latest[$id]['title'] ?? '', 'mods' => $latest[$id]['mods'] ?? [], 'maps' => $latest[$id]['maps'] ?? [],
            'unknown' => $latest !== null && ($latest[$id]['title'] ?? '') === '',
        ], $ids)]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::WRITE);
        $data = $request->validate([
            'sum' => ['required', 'string', 'size:40'],
            'items' => ['present', 'array', 'list', 'max:600'], 'items.*' => ['required', 'string', 'regex:/^\d{1,20}$/D'],
            'mods' => ['present', 'array', 'list', 'max:600'], 'mods.*' => ['required', 'string', 'max:100', 'regex:/^[^;\x00-\x1f\x7f]+$/D'],
            'maps' => ['present', 'array', 'list', 'max:300'], 'maps.*' => ['required', 'string', 'max:100', 'regex:/^[^;\x00-\x1f\x7f]+$/D'],
        ]);
        $this->alone($server, fn () => $this->put($server, $data, $data['sum']));
        $this->log($server, 'mods', ['items' => count($data['items']), 'mods' => count($data['mods'])]);

        return $this->index($request, $server);
    }

    /** The three lists as they were before the last change. Every other line of the file stays as it is now. */
    public function undo(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::WRITE);
        $this->alone($server, function () use ($server): void {
            $files = new ServerFiles($server);
            $last = $this->history($files, 'mods')[0] ?? throw new Refused('no_copy', 404);
            $old = $files->text(ServerFiles::OURS."/history/{$last['file']}") ?? throw new Refused('no_copy', 404);
            $this->put($server, Mods::lists($old), null);
        });
        $this->log($server, 'mods_back');

        return $this->index($request, $server);
    }

    /** @param array{items: list<string>, mods: list<string>, maps: list<string>} $lists */
    private function put(Server $server, array $lists, ?string $sum): void
    {
        $files = new ServerFiles($server);
        $path = Place::of($server)->ini();
        $ini = $files->text($path) ?? throw new Refused('no_ini', 404);
        throw_if($sum !== null && sha1($ini) !== $sum, new Refused('changed'));
        $had = Mods::lists($ini);
        $limit = (int) Allowed::limit($server, 'mods', 0);
        // Lowering the limit takes nothing away; only more than before is refused.
        throw_if($limit > 0 && count($lists['items']) > max($limit, count($had['items'])), new Refused('limit', 409, ['count' => $limit]));
        $new = $ini;
        foreach (self::LINES as $which => $key) {
            if ($lists[$which] !== $had[$which]) {
                $new = Ini::set($new, $key, implode(';', $lists[$which]));
            }
        }
        if ($new !== $ini) {
            $this->keep($files, 'mods', self::modLines($ini));
            $files->write($path, $new);
        }
    }
}
