#!/usr/bin/env bash
# Build the one-line command drone-ssh runs on the container.
#
# lib.sh and remote-password-expire-payload.sh used to end on a closing brace
# with no newline. Concatenating the next file glued that brace onto the
# following token, so bash never closed the function and failed with
# "syntax error: unexpected end of file". Every part is terminated with a
# newline here, even when the source file already has one.
set -euo pipefail

if [[ "$#" -ne 1 ]]; then
  echo "Usage: build-remote-payload.sh DEST" >&2
  exit 1
fi

dest="$1"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo_root="$(cd "$here/../.." && pwd)"

name_list=()
if [[ -n "${ENV_NAMES:-}" ]]; then
  read -r -a name_list <<< "$ENV_NAMES"
fi
for name in "${name_list[@]}"; do
  if [[ ! "$name" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
    echo "Refusing to export ${name}" >&2
    exit 1
  fi
done

append_part() {
  cat "$1"
  printf '\n'
}

support_b64="$(base64 -w0 "${repo_root}/php/ExpireMemberPasswordsSupport.php" | tr -d '\n')"
session_b64="$(base64 -w0 "${repo_root}/php/ExpireMemberSessionSupport.php" | tr -d '\n')"
main_b64="$(base64 -w0 "${repo_root}/php/ExpireAllMemberPasswords.php" | tr -d '\n')"

body="$(mktemp)"
cleanup() {
  rm -f "$body"
}
trap cleanup EXIT

{
  append_part "$here/lib.sh"
  for name in "${name_list[@]}"; do
    printf 'export %s=%q\n' "$name" "${!name-}"
  done
  printf 'SECURITY_PHP_SUPPORT_B64=%q\n' "$support_b64"
  printf 'SECURITY_PHP_SESSION_B64=%q\n' "$session_b64"
  printf 'SECURITY_PHP_MAIN_B64=%q\n' "$main_b64"
  append_part "$here/remote-password-expire-payload.sh"
  append_part "$here/remote-password-expire.sh"
} > "$body"

bash -n "$body"

# One physical line. drone-ssh 1.8.1 passes the script file to a single SSH
# exec. A single line stays one command if a client also splits the file on
# newlines (script.stop). printf %s avoids echo treating a leading dash as a flag.
encoded="$(base64 < "$body" | tr -d '\n')"
printf "/bin/bash -c 'set -o pipefail; printf %%s %s | base64 -d | /bin/bash'\n" "$encoded" > "$dest"
