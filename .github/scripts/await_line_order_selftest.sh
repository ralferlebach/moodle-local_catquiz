#!/usr/bin/env bash
# Self-test of await_line_order.sh against local git origins (no network). Exit 0 = all cases as expected.
#
# Every case names its own AWAIT_PINNED (0 = a run that may wait for the push of line 1.3, 1 = refs chosen for the
# run). The calling environment must not decide a case: the install matrix runs the real check with AWAIT_PINNED=1,
# and a self-test that inherited it failed its waiting case (runs 47890553846 and 47890172517 of 07.12.2026).
set -uo pipefail
here=$(cd "$(dirname "$0")" && pwd)
script=$here/await_line_order.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
export AWAIT_SLEEP=1 GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
fails=0

origin() { # origin <name> <version>: a bare origin with branch "line" carrying that version
    git init -q --bare "$work/$1.git"
    git init -q "$work/$1.src"
    git -C "$work/$1.src" checkout -q -b line
    printf '<?php\ndefined("MOODLE_INTERNAL") || die();\n$plugin->version = %s;\n' "$2" > "$work/$1.src/version.php"
    git -C "$work/$1.src" add version.php
    git -C "$work/$1.src" commit -qm "v$2"
    git -C "$work/$1.src" push -q "$work/$1.git" line 2>/dev/null
}
bump() { # bump <name> <version>
    sed -i "s/version = [0-9]*/version = $2/" "$work/$1.src/version.php"
    git -C "$work/$1.src" commit -qam "v$2"
    git -C "$work/$1.src" push -q "$work/$1.git" line 2>/dev/null
}
clone() { rm -rf -- "$work/$1"; git clone -q --depth 1 --branch line "file://$work/$1.git" "$work/$1" 2>/dev/null; }
expect() { # expect <case> <wanted rc> <pattern the output must hold, "" for none> <command...>
    local name=$1 want=$2 pattern=$3; shift 3
    "$@" > "$work/out.log" 2>&1; local rc=$?
    if [ "$rc" -eq "$want" ] && { [ -z "$pattern" ] || grep -q -- "$pattern" "$work/out.log"; }; then echo "OK   $name (rc $rc)"; else echo "FAIL $name (rc $rc, erwartet $want)"; sed 's/^/     /' "$work/out.log"; fails=1; fi
}

origin catquiz12 11; origin catquiz13 11; origin host12 5; origin host3 7
clone catquiz12; clone catquiz13; clone host12; clone host3
expect "1.3 gleich 1.2, kein Push -> rot nach dem Warten (Lauf 44 vom 22.11.)" 1 "(2/2)" \
    env AWAIT_PINNED=0 AWAIT_TRIES=2 bash "$script" "$work/catquiz12" "$work/catquiz13" line "$work/host12" "$work/host3" line
expect "festgelegte Staende -> sofort rot" 1 "(1/1)" env AWAIT_PINNED=1 AWAIT_TRIES=5 bash "$script" \
    "$work/catquiz12" "$work/catquiz13" line
( sleep 2; bump catquiz13 12 ) &
expect "1.3 kommt waehrend des Wartens -> gruen" 0 "catquiz13 12" env AWAIT_PINNED=0 AWAIT_TRIES=10 bash "$script" \
    "$work/catquiz12" "$work/catquiz13" line "$work/host12" "$work/host3" line
wait
expect "1.3 schon ueber 1.2 -> sofort gruen" 0 "host3 7" env AWAIT_PINNED=0 AWAIT_TRIES=1 bash "$script" \
    "$work/host12" "$work/host3" line
expect "1.3 unter 1.2 -> rot" 1 "is not above" env AWAIT_PINNED=0 AWAIT_TRIES=1 bash "$script" \
    "$work/host3" "$work/host12" line
expect "falsche Argumentzahl -> Aufruffehler" 2 "groups of" env AWAIT_PINNED=0 bash "$script" \
    "$work/catquiz12" "$work/catquiz13"
# The real check of the matrix: pinned refs with delivery versions (07.12.2026: 1.2 = 2026120700, 1.3 = 2026120701).
origin real12 2026120700; origin real13 2026120701; clone real12; clone real13
expect "festgelegt, reale Ordnung 1.2 < 1.3 -> sofort gruen" 0 "real12 2026120700 -> real13 2026120701" \
    env AWAIT_PINNED=1 bash "$script" "$work/real12" "$work/real13" line
expect "festgelegt, reale Ordnung vertauscht -> sofort rot" 1 "(1/1)" \
    env AWAIT_PINNED=1 bash "$script" "$work/real13" "$work/real12" line
exit $fails
