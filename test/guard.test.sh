#!/usr/bin/env bash
set -euo pipefail

run_guard() {
  local environment="$1"
  local dry_run="$2"
  local confirm="$3"
  ENVIRONMENT="$environment" DRY_RUN="$dry_run" CONFIRM="$confirm" bash -c '
    set -euo pipefail
    if [[ ! "$ENVIRONMENT" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$ ]]; then
      exit 2
    fi
    if [[ "$DRY_RUN" != "true" ]]; then
      if [[ "$CONFIRM" != "$ENVIRONMENT" ]]; then
        exit 3
      fi
    fi
  '
}

run_guard production true "" || { echo "dry run guard failed"; exit 1; }
run_guard production false production || { echo "confirm guard failed"; exit 1; }
if run_guard production false wrong 2>/dev/null; then
  echo "confirm mismatch should fail"
  exit 1
fi

echo "guard tests passed"