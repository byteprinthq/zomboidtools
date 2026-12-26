#!/usr/bin/env bash
# tests/run.sh <panel> (byteprint-live2, byteprint-all ...) [own]: every test. The extension of this folder has to be installed there.
# "own" as the second word: the code of this folder is tested inside the test processes, not the installed one.
# It makes a server, an egg and people of its own with a pretended game, and takes only those away again.
# The image of the pretended game stays: a server made for trying out may use it.
cd "$(dirname "$0")/.." || exit 2
export MSYS_NO_PATHCONV=1
[ -n "$1" ] || { echo "usage: tests/run.sh <panel> [own]"; exit 2; }
own=""; [ "$2" = own ] && own="-e ZOMBOIDTOOLSX=/tmp/zmbtl"
box=$1-panel-1 image=byteprint-zomboid-test:1 bad=0

want=$(sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' extension.json | head -1)
have=$(docker exec "$box" sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' /app/extensions/zomboidtools/extension.json 2>/dev/null | head -1)
[ -n "$own" ] || [ "$want" = "$have" ] || { echo "panel: did not run, $1 has version '${have:-none}' installed and this folder is $want"; exit 1; }
docker image inspect "$image" >/dev/null 2>&1 || docker build -q -t "$image" tests >/dev/null || { echo "panel: did not run, the image of the pretended server was not built"; exit 1; }
docker exec "$box" sh -c 'rm -rf /tmp/zmbtl; mkdir -p /tmp/zmbtl' && tar -cf - tests php plans.json database resources | docker exec -i "$box" tar -C /tmp/zmbtl -xf - || { echo "panel: did not run, the files could not be copied"; exit 1; }

part() {
    out=$(docker exec $own "$box" timeout "$2" php "/tmp/zmbtl/tests/$1.php" "${@:3}" 2>&1)
    code=$?
    last=$(printf '%s\n' "$out" | tail -1)
    count=$(printf '%s' "$last" | sed -n -e 's/^\([0-9]*\) asked, 0 wrong$/\1/p' -e 's/^All \([0-9]*\) right\.$/\1/p')
    if [ "$code" = 0 ] && [ -n "$count" ]; then
        printf '%s\n' "$out" | grep -E '^(memory:|request for|killed after|rest of the move|put back:)' | sed 's/^/  /'
        echo "$1: $count right"
    else
        printf '%s\n' "$out" | tail -25
        echo "$1: FAILED (code $code)"
        bad=1
    fi
}
out=$(timeout 60 node tests/here.mjs 2>&1); code=$?
count=$(printf '%s\n' "$out" | tail -1 | sed -n 's/^\([0-9]*\) asked, 0 wrong$/\1/p')
if [ "$code" = 0 ] && [ -n "$count" ]; then echo "page: $count right"; else printf '%s\n' "$out" | tail -25; echo "page: FAILED (code $code)"; bad=1; fi
part units 300
ls tests/samples/*.lua >/dev/null 2>&1 || echo "skipped: real sandbox files of the game, which are not ours to keep in the repository"
# The limits need a server with the game: the panel test leaves its own there, "clean" takes it away.
part panel 900 keep
part limits 60

docker exec $own "$box" timeout 300 php /tmp/zmbtl/tests/panel.php clean >/dev/null || { echo "clean: FAILED"; bad=1; }
docker exec "$box" rm -rf /tmp/zmbtl
exit $bad
