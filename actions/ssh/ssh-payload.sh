#!/usr/bin/env bash
# Write a one-line remote command that runs a bash script on the container.
# Password expiry uses build-remote-payload.sh, which also embeds the PHP sources.
set -euo pipefail

if [[ "$#" -lt 2 ]]; then
  echo "Usage: ssh-payload.sh SOURCE DEST ENV_NAME..." >&2
  exit 1
fi

src="$1"
dest="$2"
shift 2

for name in "$@"; do
  if [[ ! "$name" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
    echo "Refusing to export ${name}" >&2
    exit 1
  fi
done

src_dir="$(cd "$(dirname "$src")" && pwd)"
body="$(mktemp)"
cleanup() {
  rm -f "$body"
}
trap cleanup EXIT

# A missing trailing newline glues the next file onto the last token. A closing
# brace then stops being its own word and the function stays open until EOF.
append_part() {
  cat "$1"
  printf '\n'
}

{
  for name in "$@"; do
    printf 'export %s=%q\n' "$name" "${!name-}"
  done
  base="$(basename "$src")"
  if [[ -f "${src_dir}/lib.sh" && "$base" != "lib.sh" ]]; then
    append_part "${src_dir}/lib.sh"
  fi
  if [[ -f "${src_dir}/remote-password-expire-payload.sh" && "$base" == "remote-password-expire.sh" ]]; then
    append_part "${src_dir}/remote-password-expire-payload.sh"
  fi
  append_part "$src"
} > "$body"

bash -n "$body"

encoded="$(base64 < "$body" | tr -d '\n')"
printf "/bin/bash -c 'set -o pipefail; printf %%s %s | base64 -d | /bin/bash'\n" "$encoded" > "$dest"
