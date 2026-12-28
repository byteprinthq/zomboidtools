<?php

declare(strict_types=1);

namespace ToolsforProjectZomboid;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class ToolsforProjectZomboidProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-zomboidtools::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(
            $all = ['view', 'mods', 'sandbox', 'people', 'world', 'restart'],
            array_map(fn (string $right): string => $say("right_$right"), $all),
        ));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('eggs', 'eggs', [])->list(['max:191'], 100)->label($say('eggs'))->help($say('eggs_help')),
            Setting::make('steam', 'steam', true, ['boolean'])->field('toggle')->label($say('steam'))->help($say('steam_help')),
            Setting::make('copies', 'copies', 20, ['integer', 'between:1,100'])->field('number')->label($say('copies'))->help($say('copies_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['fits' => $user->can('ext.zomboidtools.view', $server) && Place::fits($server)]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when something is planned or waits: a panel that does not use it runs nothing.
            $schedule->call(Watch::tick(...))->everyMinute()->name('zomboidtools:watch')->withoutOverlapping(5)->when(Watch::waits(...));
        });
    }
}
