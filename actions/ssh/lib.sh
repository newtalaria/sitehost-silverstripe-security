#!/usr/bin/env bash
# Path checks shared by security remote scripts.

export SITEHOST_LIB_LOADED=1

assert_absolute_path() {
  local label="$1"
  local value="$2"
  case "$value" in
    /*) ;;
    *)
      echo "${label} must be an absolute path" >&2
      exit 1
      ;;
  esac
  case "$value" in
    *..*)
      echo "${label} must not contain .." >&2
      exit 1
      ;;
  esac
  if [[ "$value" == "/" ]]; then
    echo "Refusing to use / as ${label}" >&2
    exit 1
  fi
}
