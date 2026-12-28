#!/usr/bin/env bash
# Application processes for local development (ADR-0008): Horizon (queue worker) and the three
# Next.js dev servers. nginx/php-fpm/PostgreSQL/Redis are Homebrew services; MinIO has its own script.
#   scripts/dev/services.sh start|stop|restart|status|logs [name]
# Processes run detached with pid files in infra/local/run and logs in infra/local/logs.
# `php artisan serve` is deliberately not used: ports 8000/8001 are taken on this machine and nginx+php-fpm
# serve api.homi.loc instead.

set -e
. "$(dirname "$0")/lib.sh"

SERVICES="horizon next-landing next-app next-arm"

port_for() {
    case "$1" in
        next-landing) echo "$HOMI_NEXT_PORT_LANDING" ;;
        next-app)     echo "$HOMI_NEXT_PORT_APP" ;;
        next-arm)     echo "$HOMI_NEXT_PORT_ARM" ;;
        *)            echo "" ;;
    esac
}

# The folder a service runs in; a process that runs elsewhere is not that service.
dir_for() {
    case "$1" in
        horizon) (cd "$HOMI_ROOT/backend" && pwd -P) ;;
        *)       (cd "$HOMI_ROOT/frontend/${1#next-}" && pwd -P) ;;
    esac
}

runs_in() {
    [ "$(lsof -a -p "$1" -d cwd -Fn 2>/dev/null | sed -n 's/^n//p')" = "$2" ]
}

# The pid of a running service. A pid file outlives a reboot, and its number may belong to another program by then.
service_pid() {
    pid="$(read_pid "$1" || true)"
    if pid_alive "$pid" && runs_in "$pid" "$(dir_for "$1")"; then echo "$pid"; fi
}

# Horizon masters of this checkout that no terminal and no `composer run dev` holds (their parent is launchd): what a
# lost pid file leaves behind. Each of them takes jobs from the same queues with the code it was started with.
stray_horizons() {
    backend="$(dir_for horizon)"
    for p in $(pgrep -f '^php artisan horizon$' || true); do
        if [ "$(ps -o ppid= -p "$p" | tr -d ' ')" = 1 ] && runs_in "$p" "$backend"; then
            echo "$p"
        fi
    done
}

# The parent goes first: a Horizon master replaces a worker that died.
kill_tree() {
    children="$(pgrep -P "$1" || true)"
    kill -9 "$1" 2>/dev/null || true
    for child in $children; do kill_tree "$child"; done
}

# terminate <pid> <seconds>: SIGTERM, the seconds to finish, then SIGKILL for the process and all it started.
terminate() {
    kill "$1" 2>/dev/null || true
    for _ in $(seq "$2"); do
        pid_alive "$1" || return 0
        sleep 1
    done
    kill_tree "$1"
}

# `exec` makes the background subshell become the service, so `$!` is the service's own pid and nothing keeps the
# caller's stdout open.
start_one() {
    name="$1"
    pid="$(service_pid "$name")"
    if pid_alive "$pid"; then ok "$name already running (pid $pid)"; return; fi
    case "$name" in
        horizon)
            strays="$(stray_horizons | xargs)"
            if [ -n "$strays" ]; then fail "$name: already running without a pid file (pid $strays) → make dev-stop"; return; fi
            (cd "$HOMI_ROOT/backend" && exec nohup php artisan horizon) > "$LOG_DIR/horizon.log" 2>&1 &
            echo $! > "$RUN_DIR/horizon.pid"
            ;;
        next-landing|next-app|next-arm)
            app="${name#next-}"
            port="$(port_for "$name")"
            if port_listening "$port"; then fail "$name: port $port already in use (lsof -nP -iTCP:$port)"; return; fi
            (cd "$HOMI_ROOT/frontend/$app" && exec nohup node_modules/.bin/next dev -p "$port") > "$LOG_DIR/$name.log" 2>&1 &
            echo $! > "$RUN_DIR/$name.pid"
            ;;
        *) die "unknown service: $name" ;;
    esac
    sleep 1
    pid="$(read_pid "$name")"
    if pid_alive "$pid"; then ok "$name started (pid $pid, log $LOG_DIR/$name.log)"; else fail "$name exited immediately — see $LOG_DIR/$name.log"; fi
}

stop_one() {
    name="$1"
    pid="$(service_pid "$name")"
    # Horizon lets its workers finish the job at hand.
    if [ "$name" = horizon ]; then grace=30; else grace=5; fi
    if pid_alive "$pid"; then
        terminate "$pid" "$grace"
        ok "$name stopped"
    else
        info "$name not running"
    fi
    rm -f "$RUN_DIR/$name.pid"
    if [ "$name" = horizon ]; then
        for stray in $(stray_horizons); do
            terminate "$stray" "$grace"
            ok "$name stopped (pid $stray, not in the pid file)"
        done
    fi
    # Next dev servers sometimes leave a listener behind; free the port.
    port="$(port_for "$name")"
    if [ -n "$port" ] && port_listening "$port"; then
        lsof -nP -iTCP:"$port" -sTCP:LISTEN -t | xargs kill 2>/dev/null || true
    fi
}

status_one() {
    name="$1"
    pid="$(service_pid "$name")"
    port="$(port_for "$name")"
    if pid_alive "$pid"; then
        if [ -n "$port" ]; then
            port_listening "$port" && ok "$name running (pid $pid) on :$port" || warn "$name running (pid $pid) but :$port not listening yet"
        else
            ok "$name running (pid $pid)"
        fi
    else
        warn "$name not running → make dev-start"
    fi
}

cmd="${1:-status}"
[ "$#" -gt 0 ] && shift
targets="${*:-$SERVICES}"
case "$cmd" in
    start)   for s in $targets; do start_one "$s"; done ;;
    stop)    for s in $targets; do stop_one "$s"; done ;;
    restart) for s in $targets; do stop_one "$s"; start_one "$s"; done ;;
    status)  for s in $targets; do status_one "$s"; done; [ "$FAILS" -eq 0 ] ;;
    logs)    exec tail -n 40 -F "$LOG_DIR"/*.log /opt/homebrew/var/log/nginx/homi.*.log ;;
    *)       die "usage: services.sh start|stop|restart|status|logs [service ...]" ;;
esac
