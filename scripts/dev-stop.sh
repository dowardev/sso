#!/usr/bin/env sh
# Stops the local development servers of this project.
#
# Only the development servers of this project are stopped. A process that
# merely holds the port, or that runs from the repository without being one of
# its development servers, is left alone and reported. The supervisor that
# keeps a server alive is stopped with it, so the port really becomes free.
#
# The ports are the ones the servers were started with: the shell first, then
# the env file of the mode (the frontend one for the Vite server, the backend
# one for `artisan serve`), then the default of the tool. The generic file and
# the local variants are never a source: they do not decide a port.

PROJECT_ROOT="$(cd "$(dirname "$0")/.." && pwd)"

DEFAULT_FRONT_PORT=5173
DEFAULT_BACK_PORT=8000

# The env file of the mode of the frontend. It is the only file that decides
# the frontend port: the generic file and the local variants do not, so
# they are not in the list.
FRONT_ENV_FILES="${FRONT_ENV_FILES:-$PROJECT_ROOT/front/.env.development}"

# Whether a value names a mode. The rules are the ones of the server (see
# back/bootstrap/env-mode.php): a name is a word, and `local` is not a mode.
is_mode_name() {
  case "$1" in
    '' | *[!A-Za-z0-9_-]*) return 1 ;;
  esac

  case "$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')" in
    local) return 1 ;;
  esac

  return 0
}

# The mode of the backend, the same way the server resolves it (see
# back/bootstrap/env-mode.php): the application environment of the process
# first, then the channel of the mode, then the default of the console. An
# application environment that is not a mode (`local`) decides nothing.
BACK_MODE="${BACK_MODE:-}"
if [ -z "$BACK_MODE" ]; then
  if is_mode_name "${APP_ENV:-}"; then
    BACK_MODE="$APP_ENV"
  elif is_mode_name "${SSO_ENV_MODE:-}"; then
    BACK_MODE="$SSO_ENV_MODE"
  else
    BACK_MODE="development"
  fi
fi

BACK_MODE_FILE="${BACK_MODE_FILE:-$PROJECT_ROOT/back/.env.$BACK_MODE}"

# The file of the mode is the only file that decides the port of the backend:
# the generic file and the local variants are never a source, so they are not
# in the list.
BACK_ENV_FILES="${BACK_ENV_FILES:-$BACK_MODE_FILE}"

# The port declared in an env file. The LAST VALID declaration wins, the way
# the server resolves it (see back/bootstrap/env-port.php): a declaration that
# is not a port decides nothing and the next one is taken into account. An
# unquoted value ends at the first space or `#`, the way dotenv reads it, so
# `SERVER_PORT=4000 # the port` declares 4000. The `export` prefix is
# accepted, because dotenv accepts it and both Laravel and Vite read these
# files with dotenv.
env_port_value() {
  env_file="$1"
  env_key="$2"

  [ -f "$env_file" ] || return 0

  env_found=""

  while IFS= read -r env_line || [ -n "$env_line" ]; do
    env_line="$(printf '%s' "$env_line" | sed -e 's/^[[:space:]]*export[[:space:]]\{1,\}//')"

    case "$env_line" in
      *=*) ;;
      *) continue ;;
    esac

    env_decl_key="$(printf '%s' "${env_line%%=*}" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"

    if [ "$env_decl_key" != "$env_key" ]; then
      continue
    fi

    env_val="$(printf '%s' "${env_line#*=}" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"

    case "$env_val" in
      '"'*'"')
        env_val="${env_val#\"}"
        env_val="${env_val%\"*}"
        ;;
      "'"*"'")
        env_val="${env_val#\'}"
        env_val="${env_val%\'*}"
        ;;
      *)
        env_val="$(printf '%s' "$env_val" | sed -e 's/[ \t#].*$//')"
        ;;
    esac

    if valid_port "$env_val"; then
      env_found="$env_val"
    fi
  done < "$env_file"

  printf '%s' "$env_found"
}

# Whether a value is a port.
valid_port() {
  case "$1" in
    '' | *[!0-9]*) return 1 ;;
  esac

  [ "$1" -ge 1 ] && [ "$1" -le 65535 ]
}

# The port of the frontend: the shell, then the env file, then the default.
front_port() {
  if [ -n "${FRONT_PORT:-}" ]; then
    if valid_port "$FRONT_PORT"; then
      printf '%s' "$FRONT_PORT"
      return 0
    fi

    echo "dev-stop: ignoring the invalid FRONT_PORT value \"$FRONT_PORT\"" >&2
  fi

  # The list is split on purpose: every entry is one path.
  # shellcheck disable=SC2086
  for env_file in $FRONT_ENV_FILES; do
    port_val="$(env_port_value "$env_file" FRONT_PORT)"

    if valid_port "$port_val"; then
      printf '%s' "$port_val"
      return 0
    fi
  done

  printf '%s' "$DEFAULT_FRONT_PORT"
}

# The port of the backend: the shell, then the environment, then the env file
# of the mode, then the default. The generic file never decides a port.
back_port() {
  if [ -n "${BACK_PORT:-}" ]; then
    if valid_port "$BACK_PORT"; then
      printf '%s' "$BACK_PORT"
      return 0
    fi

    echo "dev-stop: ignoring the invalid BACK_PORT value \"$BACK_PORT\"" >&2
  fi

  # An exported SERVER_PORT is what the server listens on too.
  if [ -n "${SERVER_PORT:-}" ]; then
    if valid_port "$SERVER_PORT"; then
      printf '%s' "$SERVER_PORT"
      return 0
    fi

    echo "dev-stop: ignoring the invalid SERVER_PORT value \"$SERVER_PORT\"" >&2
  fi

  # The list is split on purpose: every entry is one path.
  # shellcheck disable=SC2086
  for env_file in $BACK_ENV_FILES; do
    port_val="$(env_port_value "$env_file" SERVER_PORT)"

    if valid_port "$port_val"; then
      printf '%s' "$port_val"
      return 0
    fi
  done

  printf '%s' "$DEFAULT_BACK_PORT"
}

FRONT_PORT="$(front_port)"
BACK_PORT="$(back_port)"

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
# test runner is not a development server of this project. The Ionic CLI is
# part of it: it starts Vite and holds it, so it has to go down with it.
is_dev_server_cmd() {
  cmd="$1"

  case "$cmd" in
    *artisan\ serve*|*server.php*|*/vite/bin/vite.js*|*/node_modules/.bin/vite\ *|*/node_modules/.bin/vite|*\ vite\ *|*/vite\ *|*@ionic/cli/bin/ionic\ serve*|*ionic-serve.mjs*) return 0 ;;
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
