#!/usr/bin/env sh
# Stops the local development servers of this project.
#
# Only the development servers of this project are stopped. A process that
# merely holds the port, or that runs from the repository without being one of
# its development servers, is left alone and reported. The supervisor that
# keeps a server alive is stopped with it, so the port really becomes free.

FRONT_PORT="${FRONT_PORT:-8101}"
BACK_PORT="${BACK_PORT:-8001}"
PROJECT_ROOT="$(cd "$(dirname "$0")/.." && pwd)"

# The command line of a process, with its arguments separated by spaces.
process_cmd() {
  ( tr '\0' ' ' < "/proc/$1/cmdline" ) 2>/dev/null || true
}

# The parent of a process.
parent_pid() {
  sed -n 's/^PPid:[[:space:]]*//p' "/proc/$1/status" 2>/dev/null || true
}

# The inodes of the sockets that are listening on the given port.
listen_inodes() {
  hexport="$(printf '%04X' "$1")"

  for table in /proc/net/tcp /proc/net/tcp6; do
    [ -r "$table" ] || continue

    awk -v port="$hexport" '
      $4 == "0A" {
        split($2, address, ":")
        if (toupper(address[2]) == port) print $10
      }' "$table"
  done
}

# Whether the process holds a socket that is listening on the given port.
pid_listens() {
  pid="$1"
  inodes="$(listen_inodes "$2")"

  [ -n "$inodes" ] || return 1

  for fd in /proc/"$pid"/fd/*; do
    link="$(readlink "$fd" 2>/dev/null || true)"

    case "$link" in
      socket:\[*\]) ;;
      *) continue ;;
    esac

    inode="${link#socket:[}"
    inode="${inode%]}"

    for known in $inodes; do
      [ "$inode" = "$known" ] && return 0
    done
  done

  return 1
}

# Whether the command line is the one of a development server. The patterns
# are deliberately precise: a loose `*vite*` also matches `vitest`, and a
# test runner is not a development server of this project.
is_dev_server_cmd() {
  cmd="$1"

  case "$cmd" in
    *artisan\ serve*|*server.php*|*/vite/bin/vite.js*|*/node_modules/.bin/vite\ *|*/node_modules/.bin/vite|*\ vite\ *|*/vite\ *) return 0 ;;
    *) return 1 ;;
  esac
}

# Whether the process is one of the development servers of this project: it
# looks like one and it runs from this project.
is_dev_server() {
  pid="$1"
  cmd="$(process_cmd "$pid")"

  is_dev_server_cmd "$cmd" || return 1

  cwd=""
  [ -r "/proc/$pid/cwd" ] && cwd="$(readlink "/proc/$pid/cwd" 2>/dev/null || true)"

  case "$cwd" in "$PROJECT_ROOT" | "$PROJECT_ROOT"/*) return 0 ;; esac
  case "$cmd" in *"$PROJECT_ROOT"*) return 0 ;; esac

  return 1
}

# The chain this script runs under, so that it never stops one of its ancestors.
self_chain() {
  pid="$$"

  while [ -n "$pid" ] && [ "$pid" != "0" ]; do
    echo "$pid"; pid="$(parent_pid "$pid")"
  done
}

# Stops the listener and the supervisor that keeps it alive.
stop_listener() {
  pid="$1"
  port="$2"
  parent=""

  if kill "$pid" 2>/dev/null; then
    echo "dev-stop: stopped pid $pid on port $port"
  else
    echo "dev-stop: could not stop pid $pid on port $port" >&2
    return 1
  fi

  # `php artisan serve` keeps its worker alive, so the supervisor has to go too.
  # Only one level up, and only when it is one of our dev servers.
  parent="$(parent_pid "$pid")"

  if [ -n "$parent" ] && [ "$parent" != "0" ] && [ "$parent" != "1" ]; then
    case " $(self_chain) " in
      *" $parent "*) return 0 ;;
    esac

    if is_dev_server "$parent"; then
      if kill "$parent" 2>/dev/null; then
        echo "dev-stop: stopped supervisor pid $parent"
      fi
    fi
  fi

  return 0
}

# The processes that are listening on the given port.
listeners() {
  port="$1"
  pids=""

  if command -v lsof >/dev/null 2>&1; then
    pids="$(lsof -ti "tcp:$port" -sTCP:LISTEN 2>/dev/null || true)"
  elif command -v fuser >/dev/null 2>&1; then
    # fuser also reports the clients connected to the port, so only the
    # processes that really listen on it are kept.
    for pid in $(fuser -n tcp "$port" 2>/dev/null | tr -s ' ' '\n' | grep -E '^[0-9]+$' || true); do
      if pid_listens "$pid" "$port"; then
        pids="$pids $pid"
      fi
    done
  else
    echo "dev-stop: neither lsof nor fuser is available, cannot find the process on port $port" >&2
    return 1
  fi

  echo "$pids"
}

stop_port() {
  port="$1"
  stopped=0
  failed=0
  pids=""

  pids="$(listeners "$port")" || return 1

  for pid in $pids; do
    if is_dev_server "$pid"; then
      if stop_listener "$pid" "$port"; then
        stopped=1
      else
        failed=1
      fi
    else
      echo "dev-stop: left pid $pid on port $port alone, it is not a development server of this project" >&2
      failed=1
    fi
  done

  if [ "$stopped" = 0 ] && [ "$failed" = 0 ]; then
    echo "dev-stop: nothing was listening on port $port"
  fi

  return "$failed"
}

status=0

stop_port "$FRONT_PORT" || status=1
stop_port "$BACK_PORT" || status=1

exit "$status"
