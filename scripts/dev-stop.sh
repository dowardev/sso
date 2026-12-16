#!/usr/bin/env sh
# Stops the local development servers of this project.
#
# `pnpm run dev` starts the frontend and the backend. The frontend refuses to
# start when its port is already taken (strictPort), instead of silently
# moving to the next free port and leaving two instances of the same project
# running. The way out is to stop what is running, or to pick other ports
# with FRONT_PORT and BACK_PORT.
#
# Usage:
#   pnpm run dev:stop
#   FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev:stop

FRONT_PORT="${FRONT_PORT:-8101}"
BACK_PORT="${BACK_PORT:-8001}"

listeners() {
  port="$1"

  if command -v lsof >/dev/null 2>&1; then
    lsof -ti "tcp:$port" 2>/dev/null || true
  elif command -v fuser >/dev/null 2>&1; then
    fuser -n tcp "$port" 2>/dev/null | tr -s ' ' '\n' | grep -E '^[0-9]+$' || true
  else
    echo "dev-stop: neither lsof nor fuser is available, cannot find the process on port $port" >&2
  fi
}

stop_port() {
  port="$1"

  for pid in $(listeners "$port"); do
    if kill "$pid" 2>/dev/null; then
      echo "dev-stop: stopped pid $pid on port $port"
    else
      echo "dev-stop: could not stop pid $pid on port $port" >&2
    fi
  done
}

stop_port "$FRONT_PORT"
stop_port "$BACK_PORT"
