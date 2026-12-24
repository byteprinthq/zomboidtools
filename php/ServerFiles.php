<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;

/** The files of one server, through the node. Paths are always seen from the root of the server. */
final class ServerFiles
{
    /** Everything of ours lies in here, so that a person can find it and remove it. */
    public const string OURS = '.zomboidtools';

    /** More than this is not listed: a list of that size would not fit into the memory of the panel. */
    private const int MOST_FILES = 50_000;

    private const int MOST_BYTES = 24 * 1024 * 1024;

    /** Lists up to this long are remembered; of the longer ones only the last, or two of them would not fit. */
    private const int SMALL = 500;

    private ?string $large = null;

    private readonly FilesClient $files;

    /** @var array<string, true> folders that were seen */
    private array $known = ['' => true];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @var array<string, array<string, array{name: string, size: int, changed: string, folder: bool}>> */
    private array $listed = [];

    /** @return array<string, array{name: string, size: int, changed: string, folder: bool}> empty when the folder is not there */
    public function in(string $folder): array
    {
        $folder = trim($folder, '/');
        $folder = $folder === '.' ? '' : $folder;
        if (isset($this->listed[$folder])) {
            return $this->listed[$folder];
        }
        if (! $this->there($folder)) {
            return [];
        }
        try {
            $all = $this->list($folder);
        } catch (DaemonConnectionException $problem) {
            throw_unless($this->missing($problem, $folder), $problem);

            return [];
        }
        if (count($all) > self::SMALL) {
            if ($this->large !== null) {
                unset($this->listed[$this->large]);
            }
            $this->large = $folder;
        }

        return $this->listed[$folder] = $all;
    }

    /**
     * Asked of the node directly: the panel's own getDirectory() checks every entry with the validator, which runs out of memory
     * at some thousand files, and a map folder has tens of thousands.
     *
     * @return array<string, array{name: string, size: int, changed: string, folder: bool}>
     */
    private function list(string $folder): array
    {
        $body = DaemonConnection::forNode($this->server->node)
            ->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => "/$folder"]])
            ->body();
        throw_if(strlen($body) > self::MOST_BYTES, new Refused('too_many'));
        $found = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        unset($body);
        throw_unless(is_array($found), new Refused('unreadable'));
        throw_if(count($found) > self::MOST_FILES, new Refused('too_many'));
        $all = [];
        foreach ($found as $at => $file) {
            unset($found[$at]);
            // A link could lead anywhere, so it is not ours to move or read.
            if (! is_array($file) || ! is_string($file['name'] ?? null) || ($file['symlink'] ?? false)) {
                continue;
            }
            $name = $file['name'];
            $all[$name] = ['name' => $name, 'size' => (int) ($file['size'] ?? 0), 'changed' => (string) ($file['modified'] ?? ''), 'folder' => ($file['file'] ?? true) !== true];
            if ($all[$name]['folder']) {
                $this->known[ltrim("$folder/$name", '/')] = true;
            }
        }

        return $all;
    }

    /** The node writes an error into its log for every folder that is not there. So from the root on, one after the other. */
    private function there(string $folder): bool
    {
        if (! isset($this->known[$folder])) {
            $this->in(str_contains($folder, '/') ? dirname($folder) : '');
        }

        return isset($this->known[$folder]);
    }

    public function text(string $path, int $most = 1_000_000): ?string
    {
        $path = trim($path, '/');
        // The node breaks off when it is asked to read a folder, which looks as if it were away.
        if ($this->in(str_contains($path, '/') ? dirname($path) : '')[basename($path)]['folder'] ?? true) {
            return null;
        }
        try {
            return $this->files->getContent('/'.$path, $most);
        } catch (DaemonConnectionException $problem) {
            throw_unless($this->missing($problem, $path), $problem);

            return null;
        }
    }

    /** Wings answers 404 for what is not there, but 500 when already a folder above it is missing. */
    private function missing(DaemonConnectionException $problem, string $path): bool
    {
        if (in_array($problem->getStatusCode(), [400, 404], true)) {
            return true;
        }
        $path = trim($path, '/');
        $above = str_contains($path, '/') ? dirname($path) : '/';

        return $path !== '' && $problem->getStatusCode() === 500 && ! isset($this->in($above)[basename($path)]);
    }

    public function write(string $path, string $content): void
    {
        $this->files->putContent('/'.$path, $content);
        $this->listed = [];
    }

    /** With every folder above it. */
    public function folder(string $path): void
    {
        $above = '';
        foreach (explode('/', $path) as $part) {
            if (! $this->there($above.$part)) {
                $this->files->createDirectory($part, '/'.$above);
                $this->listed = [];
                $this->known[$above.$part] = true;
            }
            $above .= "$part/";
        }
    }

    /** @param list<array{from: string, to: string}> $moves */
    public function move(array $moves): void
    {
        foreach (array_chunk($moves, World::AT_ONCE) as $some) {
            $this->files->renameFiles('/', $some);
        }
        $this->known = ['' => true];
        $this->listed = [];
    }

    public function remove(string ...$paths): void
    {
        $this->files->deleteFiles('/', array_values($paths));
        $this->known = ['' => true];
        $this->listed = [];
    }
}
