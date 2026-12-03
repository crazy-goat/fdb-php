#!/usr/bin/env bash
# Stop and remove the Docker test stack of this worktree.
# Called by bin/worktree-done.sh before the worktree is removed.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

if [[ -f .env.worktree ]]; then
  set -a
  # shellcheck disable=SC1091
  . ./.env.worktree
  set +a
  export COMPOSE_ENV_FILES="$PWD/.env.worktree"
else
  echo "COMPOSE_ENV_FILES is missing (.env.worktree not found); refusing to stop the worktree stack." >&2
  exit 1
fi

if ! docker compose config >/dev/null; then
  echo "docker compose config failed; refusing to stop the worktree stack." >&2
  exit 1
fi

echo "docker compose down: ."
docker compose down -v --remove-orphans
