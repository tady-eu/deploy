#!/usr/bin/env bash
# End-to-end test of bluegreen.php: deploys tests/fixture to a Docker-in-Docker
# fake server (sshd + own Docker daemon) and runs the failure drills.
# Usage: tests/run.sh        run all drills
#        tests/run.sh down   remove the server container and its Docker volume
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD
NAME=bg-test
KEY=$ROOT/var/deploy-test/id_ed25519
LOG=$ROOT/var/deploy-test/run.log
APP=/srv/apps/fixture

if [ "${1:-}" = down ]; then
    docker rm -f $NAME >/dev/null 2>&1 || true
    docker volume rm -f bg-test-docker >/dev/null
    exit 0
fi

pass() { echo "ok   $*"; }
fail() { echo "FAIL $*" >&2; echo "--- tail of $LOG" >&2; tail -40 "$LOG" >&2; exit 1; }
assert_eq() { if [ "$1" = "$2" ]; then pass "$3"; else fail "$3: expected '$2', got '$1'"; fi; }
assert() { if eval "$1"; then pass "$2"; else fail "$2"; fi; }

dep() { echo "+ dep $*" >>"$LOG"; vendor/bin/dep -f tests/deploy.php "$@" test -n >>"$LOG" 2>&1; }
# expect_fail <log pattern> <dep args>: must fail, and for the drilled reason (not e.g. a Deployer hiccup).
expect_fail() {
    local pattern=$1 from
    shift
    from=$(($(wc -l <"$LOG") + 1))
    if dep "$@"; then fail "dep $* should have failed"; fi
    tail -n +"$from" "$LOG" | grep -qF -- "$pattern" || fail "dep $* failed, but not with '$pattern'"
}
srv() { docker exec -u deploy $NAME sh -c "$1"; }
get() { docker exec $NAME curl -fsS "127.0.0.1:10030/${1:-}"; }
live() { srv "basename \"\$(readlink $APP/current)\""; }
releases() { srv "ls $APP/releases | sort -n | tr '\n' ' '"; }
running() { # running <release> [service]
    docker exec $NAME docker ps -q --filter "label=com.docker.compose.project=fixture-r$1" \
        ${2:+--filter "label=com.docker.compose.service=$2"} | wc -l
}
unlocked() { srv "test ! -f $APP/.dep/deploy.lock"; }

# push <static token> [command run in the snapshot]: fixture snapshot -> server repo (this repo stays untouched).
push() {
    local tmp token=$1
    shift
    tmp=$(mktemp -d)
    cp -r tests/fixture/. "$tmp"
    echo "$token" >"$tmp/public/static.txt"
    if [ $# -gt 0 ]; then (cd "$tmp" && "$@"); fi
    git -C "$tmp" init -q -b main
    git -C "$tmp" add -A
    git -C "$tmp" -c user.name=test -c user.email=test@localhost commit -qm "$token"
    GIT_SSH_COMMAND="ssh -i $KEY -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR" \
        git -C "$tmp" push -qf ssh://deploy@127.0.0.1:2222/srv/git/fixture.git main
    rm -rf "$tmp"
}

# After a failed deploy: release 2 still live and nothing of the failed release left.
assert_untouched() {
    assert_eq "$(get)" 2 "$1: release 2 still serves"
    assert_eq "$(live)" 2 "$1: current -> 2"
    assert_eq "$(releases)" "1 2 " "$1: failed release dir removed"
    assert_eq "$(running "$2")" 0 "$1: no containers of release $2"
    assert unlocked "$1: lock released"
}

wait_for() { # wait_for <seconds> <command>
    for _ in $(seq "$1"); do eval "$2" >/dev/null 2>&1 && return 0; sleep 1; done
    return 1
}

# --- setup
mkdir -p "$(dirname "$KEY")"
: >"$LOG"
[ -f "$KEY" ] || ssh-keygen -q -t ed25519 -N '' -f "$KEY"
docker build -q -t bg-test-server tests/server >/dev/null
docker rm -f $NAME >/dev/null 2>&1 || true
docker run -d --privileged --name $NAME -p 127.0.0.1:2222:22 \
    -v bg-test-docker:/var/lib/docker -v "$KEY.pub:/keys/id.pub:ro" bg-test-server >/dev/null
wait_for 60 "docker exec $NAME docker info" || fail "server Docker daemon did not start"
# Leftovers of an earlier run on the same volume; images stay as build cache. Restarted
# containers recreate their bind-mount source $APP as root, so it goes too.
docker exec $NAME sh -c "docker ps -aq | xargs -r docker rm -f; docker network prune -f; rm -rf $APP" >/dev/null
pass "server up"

# --- drills
dep test:endpoint || fail "D0 workers must reach the master over IPv4"
pass "D0 workers reach the master over IPv4"
push t1
dep bg:edge || fail "D0 bg:edge"
assert_eq "$(docker exec $NAME curl -s -o /dev/null -w '%{http_code}' 127.0.0.1:10030/)" 503 "D0 edge without release answers 503"

dep deploy || fail "D1 deploy"
assert_eq "$(get)" 1 "D1 release 1 serves PHP"
assert_eq "$(get static.txt)" t1 "D1 release 1 serves static files"
assert_eq "$(running 1 worker)" 1 "D1 worker runs in release 1"
srv "echo secret > $APP/shared/secret"
assert_eq "$(docker exec $NAME docker exec fixture-edge-nginx-1 sh -c 'ls -A /app/shared /app/.dep; ls /app/releases' | tr '\n' ' ')" \
    "/app/.dep:  /app/shared: 1 " "D1 nginx sees releases, but not shared/ and .dep/"

push t2
docker exec -d $NAME sh -c 'rm -f /tmp/stop /tmp/result; ok=0; bad=0
    while [ ! -f /tmp/stop ]; do
        if curl -fs -o /dev/null 127.0.0.1:10030/ && curl -fs -o /dev/null 127.0.0.1:10030/static.txt
        then ok=$((ok+1)); else bad=$((bad+1)); fi
    done; echo "$bad $ok" > /tmp/result'
dep deploy || fail "D2 deploy"
docker exec $NAME touch /tmp/stop
wait_for 10 "docker exec $NAME test -f /tmp/result" || fail "D2 load loop did not stop"
read -r bad ok < <(docker exec $NAME cat /tmp/result)
assert_eq "$bad" 0 "D2 no failed requests during the switch ($ok ok)"
assert_eq "$(get)" 2 "D2 release 2 serves PHP"
assert_eq "$(get static.txt)" t2 "D2 release 2 serves static files"
assert_eq "$(running 1)" 0 "D2 release 1 is down"
assert "docker exec $NAME docker image inspect fixture-app:1 >/dev/null" "D2 image of release 1 kept"
assert_eq "$(running 2 worker)" 1 "D2 worker runs in release 2"

push t3 rm healthy
expect_fail "is unhealthy" deploy
assert_untouched "D3 unhealthy release" 3

push t4
expect_fail "exec -T app sh -c" deploy -o "bg_pre_switch=exit 1"
assert_untouched "D4 failing pre-switch" 4

expect_fail "nginx.conf test failed" deploy -o "bg_nginx=not nginx"
assert_untouched "D5 broken nginx config" 5

expect_fail "returned error: 500" deploy -o "bg_smoke=http://127.0.0.1:10030/__fail"
assert_untouched "D6 failing smoke test" 6

expect_fail "not a valid object name: nope" deploy -o branch=nope
assert_untouched "D6b failure before build" 7

dep rollback || fail "D7 rollback"
assert_eq "$(get)" 1 "D7 release 1 serves again"
assert "srv 'test -f $APP/releases/2/BAD_RELEASE'" "D7 release 2 marked bad"
assert_eq "$(running 2)" 0 "D7 release 2 is down"
assert_eq "$(running 1 worker)" 1 "D7 worker runs in release 1"
assert unlocked "D7 lock released"

push t8
dep deploy || fail "D8 deploy after rollback"
assert_eq "$(get)" 8 "D8 release 8 serves after rollback"
assert_eq "$(get static.txt)" t8 "D8 static files of release 8"

dep deploy || fail "D9 deploy"
dep deploy || fail "D9 deploy"
assert_eq "$(releases)" "8 9 10 " "D9 keep_releases=3"
assert_eq "$(docker exec $NAME docker image ls fixture-app --format '{{.Tag}}' | sort -n | tr '\n' ' ')" "8 9 10 " \
    "D9 images follow release dirs"

push t11 rm .dockerignore
expect_fail "Deploy files in the image" deploy
assert_eq "$(live)" 10 "D9b deploy files in image: release 10 still live"
assert_eq "$(releases)" "8 9 10 " "D9b deploy files in image: failed release dir removed"
push t12

dep deploy &
first=$!
wait_for 30 "srv 'test -f $APP/.dep/deploy.lock'" || fail "D10 first deploy never took the lock"
dep deploy || true
wait $first || fail "D10 first deploy"
assert "grep -q 'Deploy locked' '$LOG'" "D10 second deploy refused by the lock"
assert_eq "$(get)" "$(live)" "D10 live release consistent"
assert unlocked "D10 lock released"

current=$(live)
docker restart $NAME >/dev/null
wait_for 60 "[ \"\$(get)\" = $current ]" || fail "D11 release $current not back after daemon restart"
assert_eq "$(docker exec $NAME docker ps --format '{{.Label "com.docker.compose.project"}}' | sort -u | tr '\n' ' ')" \
    "fixture-edge fixture-r$current " "D11 only edge and the live release run after restart"

echo "all drills passed (log: $LOG)"
