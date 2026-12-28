# Tools for Project Zomboid

What a person who runs a Project Zomboid server does by hand, on one page: Workshop mods that stay in step, sandbox rules as a form, players, world resets with a
way back, and restarts with warnings.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The overview of a Project Zomboid server with a planned restart, players, day in the game and mods](art/page.webp)

This is not an official tool. It has nothing to do with The Indie Stone or Valve.

**Not tried with a real Project Zomboid server.** Everything was built from public descriptions of the game's files and console commands and tried against a
pretended server (`tests/pz.py`) on a real panel and node. Where the real game differs, the page says what it could not read instead of guessing.

## What you get

A page "Tools for Project Zomboid" on every server that runs the game:

- **Overview**: is it running, who is on, the day and date inside the game, how many mods are on, and a list of what needs attention.
- **Mods**: paste Workshop links, numbers or a collection. `WorkshopItems`, `Mods` and `Map` are kept together: maps of a mod are put above the map of the game, and
  removing an item takes its mods and maps with it. The page reads what the server downloaded and names what is wrong (a mod that is missing, listed twice, needs
  another one or stands before it, a map that is not listed or stands too low, an item with nothing switched on, an update waiting). One press repairs order and
  doubles. The change is shown before it is written, the old `WorkshopItems`, `Mods` and `Map` lines are kept, and the last change can be undone. The list can be copied or pasted as three lines.
- **Sandbox rules**: `SandboxVars.lua` as a form with the game's own explanations and choices, taken from your file. Four presets with a preview. Only the values you
  change are rewritten; every other byte, also settings from mods, stays. The file is never run as code; a file with anything else in it is left alone.
- **Players**: who is on, accounts and whitelist, access levels, kick, ban and lift bans. Done with the game's own commands; the server's answer is shown.
- **World reset**: zombies and animals, explored areas, vehicles, characters, the whole world, or the accounts. Nothing is deleted: the files move into
  `.zomboidtools` on the server and can be put back.
- **Messages and restarts**: say something to everybody, restart with warnings, and restart by itself when a mod was updated (once for each update).

## Every feature in pictures

### See how things stand

Is it running, who is on, which day it is in the game, how many mods are on and what needs attention.

![Overview with a planned restart, four figures and three problems with mods](art/page.webp)

### Keep mods in step

Paste Workshop links, numbers or a collection. Items, mods and maps are kept together, and problems are named.

![Workshop items with their mods, and three problems found](art/mods.webp)

### Repair the order with one press

The change is shown before it is written, and the last change can be undone.

![Dialog that shows the changed order of mods and maps before it is saved](art/repair.webp)

### Change the sandbox rules in a form

With the game's own explanations and choices, taken from your file.

![Sandbox rules in groups with four ready presets](art/sandbox.webp)

### Use a preset, with a preview

Every value that changes is listed. Only those values are rewritten.

![Dialog listing each rule from old to new for the preset Hard survival](art/preset.webp)

### Look after players

Who is on, accounts and whitelist, access levels, kick, ban and lift bans.

![Players online, accounts with access levels and the list of bans](art/people.webp)

### Reset parts of the world

Choose what starts fresh. What goes is kept as a safety copy and can be put back.

![Parts of the world to choose and a safety copy of an earlier reset](art/world.webp)

### Read before you reset

The server has to be off. The dialog says what moves.

![Dialog that asks to confirm the reset of the chosen part](art/reset.webp)

### Warn, then restart

Say something to everybody, restart with warnings, or restart by itself after a mod update.

![Message field, restart with warnings and the planned restart](art/restart.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same overview in Arabic, laid out from right to left"> <img src="art/phone.webp" width="26%" alt="The overview on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/zomboidtools/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/zomboidtools

The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

## Settings (admin)

| Setting | Default | |
|---|---|---|
| Eggs of the game | empty | Empty: recognised by the start command or the egg's name. |
| Ask Steam about Workshop items | on | Titles and updates. |
| Earlier versions kept | 20 | Copies of the ini and the sandbox file per server. |

## Rights of subusers

`view`, `mods`, `sandbox`, `people`, `world`, `restart`. On top of these the panel's own rights count: reading files to see, creating and updating files to change,
the console for commands, stop and restart for those, deleting files to remove or put back a safety copy.

## What leaves the panel

Only the numbers of Workshop items, to `api.steampowered.com` (no key), from the panel, not from the browser. It can be switched off.

## Through Zrzur

With the extension Zrzur Bot installed: a restart is coming, a planned restart did not happen, a world reset is done. Without it nothing changes.

## With Plans

Shown on Project Zomboid eggs. Limits: Workshop items per server, and whether restarting by itself may be switched on.

## Limits, said openly

- The game has no dependable soft reset for dedicated servers, so none is offered. There is no way to renew loot that keeps buildings: "explored areas" removes what players built.
- The day in the game is read from `map_t.bin`, as of the last save.
- Before a change to the settings file only its `WorkshopItems`, `Mods` and `Map` lines are kept, never the rest, which holds the passwords of the server. Older whole copies are cut down the next time the Mods tab of that server is opened.
- A reset or putting back runs in the queue, 500 files at a time, with its progress on the page. If it stops (server started, node away) the page says so and offers to go on or to put back. Loose files of Build 41 are moved one by one in groups; whole folders are moved as folders.
- The account database is only read if the three tables in it are plain tables.
- The account list is read from the game's database; it is never written. Passwords are never read. Adding a player sends the password as a console command, so the server may print it in its console.
- Commands need the server's console to reach the game, as the common egg does.
- The names and explanations of sandbox settings are in the language the server wrote them in (usually English).
- Level names and columns differ between Build 41 and 42. A level the server refuses is shown in its answer.
- Copies in `.zomboidtools` count towards the server's disk space. They can also be seen and deleted through the file manager.
- Restart warnings are given at 30, 15, 10, 5 and 1 minutes, on a clock that ticks once a minute.
- A list of hundreds of mods is read in several steps the first time.

## Remove it

    blx remove zomboidtools

What was set in the game stays. Safety copies stay in the folder `.zomboidtools` of each server. The tables `zomboidtools_servers` (restarts and messages that are planned or set) and `zomboidtools_moves` (the list of world resets) stay in the
panel's database and are used again after a new install. `DROP TABLE zomboidtools_moves, zomboidtools_servers;` and
`DELETE FROM migrations WHERE migration LIKE '%zomboidtools%';` remove them.

## Build it yourself

    blx dev

Tests: `tests/units.php` for reading and counting, `tests/panel.php` for every route and whole jobs with the pretended server (see its first lines).

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

Project Zomboid is a trademark of The Indie Stone, used here only to say what this is for.

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
