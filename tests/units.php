<?php

// Everything that reads and counts, without a panel: php tests/units.php
declare(strict_types=1);

use ToolsforProjectZomboid\Accounts;
use ToolsforProjectZomboid\Clock;
use ToolsforProjectZomboid\Console;
use ToolsforProjectZomboid\Ini;
use ToolsforProjectZomboid\Lua;
use ToolsforProjectZomboid\Mods;
use ToolsforProjectZomboid\Place;
use ToolsforProjectZomboid\Steam;
use ToolsforProjectZomboid\Vdf;

// The panel's vendor folder gives the helpers of the framework; nothing else of the panel is used.
require (getenv('PANEL') ?: '/app').'/vendor/autoload.php';
foreach (['Refused', 'Ini', 'Lua', 'Vdf', 'Clock', 'Mods', 'Console', 'Place', 'Accounts', 'Steam'] as $one) {
    require __DIR__."/../php/$one.php";
}

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".var_export($want, true).', got '.var_export($got, true)."\n";
    }
};

// Where things lie
$place = Place::in('./ProjectZomboid64 -port 1 -cachedir=/home/container/.cache -servername "My Server" -adminusername a');
$is('place', ['.cache/Server/My Server.ini', '.cache/Saves/Multiplayer/My Server', '.cache/db/My Server.db'], [$place->ini(), $place->save(), $place->accounts()]);
$is('place unnamed', 'Zomboid/Server/servertest.ini', Place::in('start-server.sh')->ini());
$is('place no way out', 'Zomboid/Server/servertest.ini', Place::in('x -cachedir=../../etc -servername ../x')->ini());

$is('a save folder tells the place', ['.cache/Server/My Server.ini', 'a/b/db/x.db', null, null], [method_exists(Place::class, 'fromSave') ? Place::fromSave($place->save())?->ini() : false,
    method_exists(Place::class, 'fromSave') ? Place::fromSave('a/b/Saves/Multiplayer/x')?->accounts() : false, method_exists(Place::class, 'fromSave') ? Place::fromSave('a/b') : false,
    method_exists(Place::class, 'fromSave') ? Place::fromSave('a/../Saves/Multiplayer/x') : false]);

// The ini
$ini = "\xEF\xBB\xBFPublicName=Ñandú = fun\r\n# Mods=no\r\nMods=a;b\r\nMap=Muldraugh, KY\r\nPassword=a b\r\n";
$is('get', 'a;b', Ini::get($ini, 'Mods'));
$is('get first line with a mark', 'Ñandú = fun', Ini::get($ini, 'PublicName'));
$is('set one line', str_replace('Mods=a;b', 'Mods=c$1\\2', $ini), Ini::set($ini, 'Mods', 'c$1\\2'));
$is('set new', $ini."WorkshopItems=1\r\n", Ini::set($ini, 'WorkshopItems', '1'));
$is('list', ['a', 'b'], Ini::list(' a;;b ;'));
$is('no new line through a value', 'value', (function () use ($ini) { try { Ini::set($ini, 'Mods', "a\nRCONPassword=x"); } catch (Exception $e) { return $e->getMessage(); } })());

// SandboxVars
$lua = <<<'LUA'
SandboxVars = {
    VERSION = 5,
    -- Changing this sets the "Population Multiplier" option. Default=Normal
    -- 1 = Insane
    -- 4 = Normal
    Zombies = 4,
    -- How long. Min: -1 Max: 2147483647 Default: 14
    WaterShutModifier = -1,
    -- Minimum=0.00 Maximum=4.00 Default=1.00
    Loot = 1.0,
    Text = "a \"b\" c",
    Odd = nil, ["spaced key"] = 3,
    Keep = { 1, 2, 3 },
    ZombieLore = {
        Speed = 2,
        ThumpNoChasing = false,
    },
    --[[ a long
    comment ]]
}

LUA;
$all = Lua::read($lua);
$is('read', ['VERSION', 'Zombies', 'WaterShutModifier', 'Loot', 'Text', 'spaced key', 'ZombieLore.Speed', 'ZombieLore.ThumpNoChasing'], array_keys($all ?? []));
$is('values', [4, -1, 1.0, 'a "b" c', false], [$all['Zombies']['value'], $all['WaterShutModifier']['value'], $all['Loot']['value'], $all['Text']['value'], $all['ZombieLore.ThumpNoChasing']['value']]);
$about = Lua::about($all['Zombies']['notes']);
$is('about choices', [[1, 4], 'Normal'], [array_column($about['options'], 'value'), $about['default']]);
$is('about limits', [0.0, 4.0, '1.00'], array_values(array_intersect_key(Lua::about($all['Loot']['notes']), ['min' => 1, 'max' => 1, 'default' => 1])));
$is('about colon form', [-1.0, 2147483647.0, '14', 'How long.'], [Lua::about($all['WaterShutModifier']['notes'])['min'], Lua::about($all['WaterShutModifier']['notes'])['max'], Lua::about($all['WaterShutModifier']['notes'])['default'], Lua::about($all['WaterShutModifier']['notes'])['help']]);
$new = Lua::write($lua, ['Zombies' => 1, 'Loot' => 2, 'ZombieLore.ThumpNoChasing' => true, 'Text' => 'x"y\\']);
$is('write only the values', str_replace(['Zombies = 4', 'Loot = 1.0', 'ThumpNoChasing = false', '"a \"b\" c"'], ['Zombies = 1', 'Loot = 2.0', 'ThumpNoChasing = true', '"x\"y\\\\"'], $lua), $new);
$is('write nothing', $lua, Lua::write($lua, []));
$is('again the same', 'x"y\\', Lua::read($new)['Text']['value']);
foreach (['SandboxVars = { a = os.execute("x") }', 'SandboxVars = { a = 1 + 1 }', 'SandboxVars = { a = 1 } print(1)', 'SandboxVars = { a = "x', 'SandboxVars = { a = b }', 'SandboxVars = {', str_repeat('SandboxVars = {', 1).str_repeat('a={', 50)] as $n => $bad) {
    $is("unreadable $n", null, Lua::read($bad));
}
foreach ([['Zombies' => '1'], ['Zombies' => true], ['Nope' => 1], ['Text' => "a\nb"], ['Loot' => INF]] as $n => $bad) {
    $is("refused $n", true, (function () use ($lua, $bad) { try { Lua::write($lua, $bad); return false; } catch (Exception) { return true; } })());
}
foreach (glob((getenv('PZ_SAMPLES') ?: __DIR__.'/samples').'/*.lua') as $sample) {
    $text = file_get_contents($sample);
    $read = Lua::read($text);
    $is('sample '.basename($sample).' readable', true, $read !== null && count($read) > 50);
    $is('sample '.basename($sample).' unchanged when rewritten', $text, Lua::write($text, array_map(fn ($one) => $one['value'], array_filter($read, fn ($one) => $one['type'] === 'int' || $one['type'] === 'bool'))));
    echo basename($sample).': '.count($read).' settings, '.count(array_filter($read, fn ($one) => Lua::about($one['notes'])['options'] !== [])).' with choices, '.count(array_filter($read, fn ($one) => Lua::about($one['notes'])['min'] !== null))." with limits\n";
}

// Steam's file
$acf = '"AppWorkshop" { "appid" "108600" "WorkshopItemsInstalled" { "111" { "size" "1" "timeupdated" "1700" "manifest" "9" } "222" { "timeupdated" "1800" } } "WorkshopItemDetails" { "111" { "timeupdated" "1" } } }';
$is('acf', ['111' => 1700, '222' => 1800], Vdf::installed($acf));
$is('said in a description', ['Foo', 'Bar B'], Steam::said("[b]text[/b]\nMod ID: Foo\nMOD ID : [b]Bar B[/b]\nWorkshop ID: 5", 'Mod\s*ID'));

// The clock of the world
$map = 'GMTM'.pack('N', 219).pack('G', 1.0).pack('N', 41).pack('N', 0).pack('G', 8.0).pack('G', 13.5).pack('N', 17).pack('N', 7).pack('N', 1993).str_repeat("\0", 20);
$is('clock', ['day' => 42, 'date' => '1993-08-18', 'time' => '13:30'], Clock::read($map));
$is('clock other file', null, Clock::read('nonsense'.str_repeat('x', 60)));
$is('clock strange date', null, Clock::read(substr($map, 0, 32).pack('N', 40).substr($map, 36)));

// Who is on
$is('players', ['Alma', 'Bob B'], Console::names(['LOG  : General , 1> Players connected (2): ', '-Alma', 'LOG  : Network , 2> something', '-Bob B', '']));
$is('players none', [], Console::names(['Players connected (0): ', '']));
$is('players not all there', null, Console::names(['Players connected (2): ', '-Alma']));
$is('players newest', ['B'], Console::names(['Players connected (1): ', '-A', 'Players connected (1): ', '-B']));
$is('fresh', ['c'], Console::fresh(['a', 'b'], ['b', 'c']));

// Mods
$seen = ['found' => true, 'partial' => false, 'local' => [], 'items' => [
    '111' => [['id' => 'Lib', 'name' => 'Lib', 'require' => [], 'maps' => []], ['id' => 'Town', 'name' => 'Town', 'require' => ['Lib'], 'maps' => ['TownMap']]],
    '222' => [['id' => 'Cars', 'name' => 'Cars', 'require' => ['Nowhere'], 'maps' => []]],
]];
$lists = ['items' => ['111', '222', '222', 'abc'], 'mods' => ['Town', 'Lib', 'Ghost', 'Town'], 'maps' => ['Muldraugh, KY']];
$found = Mods::check($lists, $seen + []);
$kinds = array_column($found['warnings'], 'kind');
sort($kinds);
$is('warnings', ['double_item', 'double_mod', 'item_off', 'map_missing', 'missing_mod', 'need_order'], $kinds);
$is('repair', ['items' => ['111', '222'], 'mods' => ['Lib', 'Town', 'Ghost'], 'maps' => ['TownMap', 'Muldraugh, KY']], $found['repair']);
$is('repaired is quiet', ['item_off', 'missing_mod'], array_column(Mods::check($found['repair'], $seen)['warnings'], 'kind') === ['item_off', 'missing_mod'] ? ['item_off', 'missing_mod'] : array_column(Mods::check($found['repair'], $seen)['warnings'], 'kind'));
$b42 = Mods::check(['items' => ['111'], 'mods' => ['\\Town'], 'maps' => ['Muldraugh, KY', 'TownMap']], $seen);
$is('backslash kept and needs added', ['\\Lib', '\\Town'], $b42['repair']['mods']);
$is('map order', true, in_array('map_order', array_column($b42['warnings'], 'kind'), true));
$waiting = Mods::check(['items' => ['333'], 'mods' => ['New'], 'maps' => []], ['found' => true, 'partial' => false, 'local' => [], 'items' => ['333' => null]]);
$is('not downloaded is not missing', ['not_downloaded'], array_column($waiting['warnings'], 'kind'));
$is('mod.info', ['id' => 'x_y', 'name' => 'A = B', 'require' => ['Lib', 'Other']], Mods::info("\xEF\xBB\xBFname=A = B\r\nid=x_y\r\nrequire=\\Lib, Other\r\n", 'folder'));

// Accounts, both shapes of the database
foreach (['b41' => ['CREATE TABLE whitelist (username TEXT, password TEXT, accesslevel TEXT, banned TEXT, steamid TEXT)', "INSERT INTO whitelist VALUES ('Alma','HASH','admin','false','765'),('Bad','HASH','','true','766')"],
    'b42' => ['CREATE TABLE whitelist (username TEXT, password TEXT, role INTEGER, steamid TEXT)', "INSERT INTO whitelist VALUES ('Alma','HASH',7,'765'),('Bad','HASH',1,'766')"]] as $build => [$make, $fill]) {
    $path = tempnam(sys_get_temp_dir(), 't');
    $db = new PDO("sqlite:$path");
    $db->exec($make);
    $db->exec($fill);
    $db->exec('CREATE TABLE bannedid (steamid TEXT, reason TEXT)');
    $db->exec("INSERT INTO bannedid VALUES ('76561198000000000','grief')");
    unset($db);
    $read = Accounts::open($path);
    $is("$build levels", ['admin', 'none'], array_column($read['accounts'], 'level'));
    $is("$build bans", ['Bad', '76561198000000000'], array_column($read['bans'], 'name'));
    $is("$build no password", false, str_contains((string) json_encode($read), 'HASH'));
    unlink($path);
}

// A database somebody made to keep a worker busy: a view in the place of a table is not asked.
$trap = (string) tempnam(sys_get_temp_dir(), 'zmbtl');
$db = new PDO("sqlite:$trap");
$db->exec('CREATE VIEW whitelist AS WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n) SELECT max(x) AS username FROM n');
unset($db);
$from = microtime(true);
try {
    Accounts::open($trap);
    $is('view refused', true, false);
} catch (Throwable $problem) {
    $is('view refused', 'whitelist is not a plain table', $problem->getMessage());
}
$is('and at once', true, microtime(true) - $from < 1);
unlink($trap);

echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
