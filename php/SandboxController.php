<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

final class SandboxController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'sandbox', ...self::READ);
        $files = new ServerFiles($server);
        $path = Place::of($server)->sandbox();
        $text = $files->text($path);
        $all = $text === null ? null : Lua::read($text);
        $fields = [];
        foreach ($all ?? [] as $one) {
            $fields[] = ['path' => $one['path'], 'key' => $one['key'], 'group' => $one['group'], 'type' => $one['type'], 'value' => $one['value']] + Lua::about($one['notes']);
        }

        return new JsonResponse(['found' => $text !== null, 'readable' => $all !== null, 'path' => $path, 'sum' => $text === null ? null : sha1($text),
            'fields' => $fields, 'history' => $this->history($files, 'sandbox')]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'sandbox', ...self::WRITE);
        $data = $request->validate(['sum' => ['required', 'string', 'size:40'], 'values' => ['required', 'array', 'min:1', 'max:600']]);
        // Names with dots mean something else to the validator, and the panel trims every text and makes nothing of an empty one.
        // These are words of the game, so they are taken from the body as it was sent.
        $sent = json_decode($request->getContent(), true);
        $values = (array) (is_array($sent) && is_array($sent['values'] ?? null) ? $sent['values'] : $request->input('values'));
        $this->alone($server, function () use ($server, $values, $data): void {
            $files = new ServerFiles($server);
            $path = Place::of($server)->sandbox();
            $text = $files->text($path) ?? throw new Refused('no_sandbox', 404);
            throw_unless(sha1($text) === $data['sum'], new Refused('changed'));
            $new = Lua::write($text, $values);
            if ($new !== $text) {
                $this->keep($files, 'sandbox', $text);
                $files->write($path, $new);
            }
        });
        $this->log($server, 'sandbox', ['count' => count($values)]);

        return $this->index($request, $server);
    }

    /** The whole file as it was before the last change. What is there now is kept too, so this can be undone. */
    public function undo(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'sandbox', ...self::WRITE);
        $this->alone($server, function () use ($server): void {
            $files = new ServerFiles($server);
            $path = Place::of($server)->sandbox();
            $last = $this->history($files, 'sandbox')[0] ?? throw new Refused('no_copy', 404);
            $old = $files->text(ServerFiles::OURS."/history/{$last['file']}") ?? throw new Refused('no_copy', 404);
            $now = $files->text($path);
            $now === null || $this->keep($files, 'sandbox', $now);
            $files->write($path, $old);
        });
        $this->log($server, 'sandbox_back');

        return $this->index($request, $server);
    }
}
