"""Pretended Project Zomboid server: the files and the answers this extension works with, and nothing else.

Written after public descriptions of the game's files and console commands. It is not the game: what the real one does can differ.
"""
import os, re, sqlite3, struct, sys, time
from pathlib import Path

home = Path(os.environ.get("PZ_HOME", "/home/container"))
os.chdir(home)


def option(name, default):
    for place, word in enumerate(sys.argv):
        if word.startswith(name + "="):
            return word.split("=", 1)[1]
        if word == name and place + 1 < len(sys.argv):
            return sys.argv[place + 1]
    return default


base = Path(option("-cachedir", str(home / "Zomboid")))
name = option("-servername", "servertest")
server, save, db = base / "Server", base / "Saves" / "Multiplayer" / name, base / "db"
for folder in (server, save / "map", save / "chunkdata", save / "zpop", db):
    folder.mkdir(parents=True, exist_ok=True)
ini = server / f"{name}.ini"
if not ini.exists():
    ini.write_text(
        "# Made by the pretended server\nPublicName=Muldraugh Nights\nMaxPlayers=16\nPVP=true\nMods=\nMap=Muldraugh, KY\nRCONPassword=not-a-real-one\n"
        "Password=\nResetID=4711\nWorkshopItems=\n", encoding="utf8")

lua = server / f"{name}_SandboxVars.lua"


def pick(about, options, default):
    lines = [f"    -- {about} Default = {options[default - 1]}"] + [f"    -- {n} = {o}" for n, o in enumerate(options, 1)]
    return "\n".join(lines) + "\n"


if not lua.exists():
    lua.write_text(
        "SandboxVars = {\n    VERSION = 6,\n"
        + pick("How many zombies there are.", ["Insane", "Very High", "High", "Normal", "Low", "None"], 4) + "    Zombies = 4,\n"
        + pick("How long an in-game day takes.", ["15 Minutes", "30 Minutes", "1 Hour", "2 Hours"], 3) + "    DayLength = 3,\n"
        + "    -- Days after the start when tap water stops. Min: -1 Max: 2147483647 Default: 14\n    WaterShutModifier = 14,\n"
        + "    -- Food found in the world. Min: 0.00 Max: 4.00 Default: 0.60\n    FoodLootNew = 0.6,\n"
        + "    -- Weapons found in the world. Min: 0.00 Max: 4.00 Default: 0.60\n    WeaponLootNew = 0.6,\n"
        + "    -- Hours until loot comes back. 0 means never. Min: 0 Max: 2147483647 Default: 0\n    HoursForLootRespawn = 0,\n"
        + "    -- Loot does not come back inside what players built.\n    ConstructionPreventsLootRespawn = true,\n"
        + pick("How often a helicopter comes.", ["Never", "Once", "Sometimes", "Often"], 2) + "    Helicopter = 2,\n"
        + "    -- New characters start with a bag of supplies.\n    StarterKit = false,\n"
        + "    ZombieLore = {\n"
        + pick("How fast zombies move.", ["Sprinters", "Fast Shamblers", "Shamblers", "Random"], 2) + "        Speed = 2,\n"
        + pick("How hard zombies hit.", ["Superhuman", "Normal", "Weak", "Random"], 2) + "        Strength = 2,\n"
        + pick("How hard a zombie is to kill.", ["Tough", "Normal", "Fragile", "Random"], 2) + "        Toughness = 2,\n"
        + "    },\n    ZombieConfig = {\n        -- Zombie count. Min: 0.00 Max: 4.00 Default: 0.65\n        PopulationMultiplier = 0.65,\n"
        + "        -- Day on which the most zombies are around. Min: 1 Max: 365 Default: 28\n        PopulationPeakDay = 28,\n    },\n}\n", encoding="utf8")

# The clock of the world: 41 nights, 18 August 1993, half past one.
(save / "map_t.bin").write_bytes(b"GMTM" + struct.pack(">ifiiffiii", 219, 1.0, 41, 0, 8.0, 13.5, 17, 7, 1993) + bytes(20))
for file in ("zpop/zpop_0_0.bin", "map/10_10.bin", "chunkdata/chunkdata_0_0.bin"):
    path = save / file
    path.parent.mkdir(parents=True, exist_ok=True)
    if not path.exists():
        path.write_bytes(os.urandom(512))
for file in ("vehicles.db", "players.db"):
    if not (save / file).exists():
        (save / file).write_bytes(os.urandom(2048))


def base_of_accounts():
    con = sqlite3.connect(db / f"{name}.db")
    con.execute("CREATE TABLE IF NOT EXISTS whitelist (id INTEGER PRIMARY KEY, username TEXT UNIQUE, password TEXT, role INTEGER, steamid TEXT, lastConnection TEXT)")
    con.execute("CREATE TABLE IF NOT EXISTS bannedid (steamid TEXT, reason TEXT)")
    con.execute("CREATE TABLE IF NOT EXISTS bannedip (ip TEXT, username TEXT, reason TEXT)")
    return con


with base_of_accounts() as con:
    if not con.execute("SELECT 1 FROM whitelist").fetchone():
        for user, role, steam in (("admin", 7, ""), ("Rosewood Ranger", 6, "76561198000000011"), ("Mara", 2, "76561198000000012"), ("ياسمين", 2, "76561198000000013"), ("Griefer42", 1, "76561198000000014")):
            con.execute("INSERT INTO whitelist (username, password, role, steamid, lastConnection) VALUES (?, 'HASHED-SECRET', ?, ?, '')", (user, role, steam))
        con.execute("INSERT INTO bannedid VALUES ('76561198000000099', 'broke into the shared base')")


def mod(item, folder, info, under="", maps=()):
    top = home / "steamapps" / "workshop" / "content" / "108600" / item / "mods" / folder
    (top / under).mkdir(parents=True, exist_ok=True)
    (top / under / "mod.info").write_text(info, encoding="utf8")
    for one in maps:
        (top / under / "media" / "maps" / one).mkdir(parents=True, exist_ok=True)


# What the game server would have downloaded: two maps and a library in one item, a Build 42 layout in another.
mod("2900000001", "RiverLib", "name=River Library\nid=RiverLib\n")
mod("2900000001", "RiverTown", "name=River Town\nid=RiverTown\nrequire=RiverLib\n", maps=("RiverTownMap",))
mod("2900000002", "OldTrucks", "name=Old Trucks\nid=OldTrucks\n", under="42")
acf = home / "steamapps" / "workshop" / "appworkshop_108600.acf"
if not acf.exists():
    items = "".join(f'\t\t"{i}"\n\t\t{{\n\t\t\t"size"\t\t"1"\n\t\t\t"timeupdated"\t\t"1700000000"\n\t\t}}\n' for i in ("2900000001", "2900000002"))
    acf.write_text(f'"AppWorkshop"\n{{\n\t"appid"\t\t"108600"\n\t"WorkshopItemsInstalled"\n\t{{\n{items}\t}}\n}}\n')

online = ["Rosewood Ranger", "Mara"]


def say(text):
    print(text, flush=True)


def told(text):
    with open("commands.txt", "a", encoding="utf8") as file:
        file.write(text + "\n")


say("LOG  : General      , 1> Loading")
say("*** SERVER STARTED ****")
for line in sys.stdin:
    line = line.rstrip("\r\n")
    told(line)
    word = line.split(" ", 1)[0]
    names = re.findall(r'"([^"]*)"', line)
    who = names[0] if names else ""
    with base_of_accounts() as con:
        if word == "players":
            say(f"Players connected ({len(online)}): \n" + "".join(f"-{p}\n" for p in online))
        elif word == "kickuser":
            if who in online:
                online.remove(who)
            say(f"User {who} kicked.")
        elif word == "banuser":
            con.execute("UPDATE whitelist SET role = 1 WHERE username = ?", (who,))
            say(f"User {who} is now banned")
        elif word == "unbanuser":
            con.execute("UPDATE whitelist SET role = 2 WHERE username = ?", (who,))
            say(f"User {who} is now un-banned")
        elif word == "banid":
            con.execute("INSERT INTO bannedid VALUES (?, '')", (line.split()[1],))
            say(f"SteamID {line.split()[1]} is now banned")
        elif word == "unbanid":
            con.execute("DELETE FROM bannedid WHERE steamid = ?", (line.split()[1],))
            say(f"SteamID {line.split()[1]} is now unbanned")
        elif word == "setaccesslevel":
            role = {"admin": 7, "moderator": 6, "gm": 5, "observer": 4, "none": 2}.get(names[1])
            if role is None:
                say(f"Access level '{names[1]}' is unknown")
            else:
                con.execute("UPDATE whitelist SET role = ? WHERE username = ?", (role, who))
                say(f"User {who} is now {names[1]}")
        elif word == "adduser":
            con.execute("INSERT OR IGNORE INTO whitelist (username, password, role, steamid, lastConnection) VALUES (?, 'HASHED-SECRET', 2, '', '')", (who,))
            say(f"User {who} created with the password {names[1]}")
        elif word == "removeuserfromwhitelist":
            con.execute("DELETE FROM whitelist WHERE username = ?", (who,))
            say(f"User {who} removed from the white list")
        elif word == "servermsg":
            say("Message sent.")
        elif word == "save":
            say("World saved")
        elif word == "makefiles":
            for n in range(int(line.split()[1])):
                (save / f"map_{n // 200}_{n % 200}.bin").write_bytes(b"x")
            say("Made")
        elif word == "quit":
            say("Quit")
            time.sleep(1)
            sys.exit(0)
        else:
            say(f"Unknown command {word}")
