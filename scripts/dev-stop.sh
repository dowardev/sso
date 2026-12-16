#!/usr/bin/env sh
# Stops the local development servers of this project.
#
# Only the servers of this project are stopped: a process that merely holds the
# port but belongs to something else is left alone and reported. The supervisor
# that keeps a server alive is stopped with it, so the port really becomes free.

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

# Whether the process belongs to this project: its working directory is inside
# the project, or its command line points into the project.
belongs_to_project() {
  pid="$1"
  cwd=""
  [ -r "/proc/$pid/cwd" ] && cwd="$(readlink "/proc/$pid/cwd" 2>/dev/null || true)"

  case "$cwd" in "$PROJECT_ROOT" | "$PROJECT_ROOT"/*) return 0 ;; esac
  case "$(process_cmd "$pid")" in *"$PROJECT_ROOT"*) return 0 ;; esac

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

    case "$(process_cmd "$parent")" in
      *artisan\ serve*|*vite*)
        if belongs_to_project "$parent" && kill "$parent" 2>/dev/null; then
          echo "dev-stop: stopped supervisor pid $parent"
        fi
        ;;
    esac
  fi

  return 0
}

stop_port() {
  port="$1"
  stopped=0
  failed=0
  pids=""

  if command -v lsof >/dev/null 2>&1; then
    pids="$(lsof -ti "tcp:$port" -sTCP:LISTEN 2>/dev/null || true)"
  elif command -v fuser >/dev/null 2>&1; then
    pids="$(fuser -n tcp "$port" 2>/dev/null | tr -s ' ' '\n' | grep -E '^[0-9]+$' || true)"
  else
    echo "dev-stop: neither lsof nor fuser is available, cannot find the process on port $port" >&2
    return 1
  fi

  for pid in $pids; do
    if belongs_to_project "$pid"; then
      if stop_listener "$pid" "$port"; then
        stopped=1
      else
        failed=1
      fi
    else
      echo "dev-stop: left pid $pid on port $port alone, it does not belong to this project" >&2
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
