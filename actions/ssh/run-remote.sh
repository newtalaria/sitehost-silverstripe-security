#!/usr/bin/env bash
# Run the payload with drone-ssh 1.8.1 (the client inside
# appleboy/ssh-action@2ead5e36573f08b82fbfce1504f1a4b05a647c6f) and record stdout.
#
# That action's capture_stdout writes "stdout<<EOF" and, because entrypoint.sh
# uses set -e and pipefail, skips the closing EOF when drone-ssh exits non-zero.
# GitHub then reports: Matching delimiter not found 'EOF'. This script writes
# the output itself with a random delimiter and always closes it.
set -euo pipefail

: "${PAYLOAD_PATH:?PAYLOAD_PATH is required}"
: "${SITEHOST_SSH_HOST:?SITEHOST_SSH_HOST is required}"
: "${SITEHOST_SSH_USER:?SITEHOST_SSH_USER is required}"
: "${SITEHOST_SSH_PRIVATE_KEY:?SITEHOST_SSH_PRIVATE_KEY is required}"
: "${SITEHOST_SSH_HOST_FINGERPRINT:?SITEHOST_SSH_HOST_FINGERPRINT is required}"

port="${SITEHOST_SSH_PORT:-22}"
timeout="${COMMAND_TIMEOUT:-15m}"
capture="${CAPTURE_STDOUT:-false}"

if [[ ! "$port" =~ ^[0-9]+$ ]]; then
  echo "SITEHOST_SSH_PORT must be a whole number." >&2
  exit 1
fi
if [[ ! -f "$PAYLOAD_PATH" ]]; then
  echo "Payload file not found: ${PAYLOAD_PATH}" >&2
  exit 1
fi

write_multiline_output() {
  local name="$1"
  local value="$2"
  local delim
  local tries=0
  delim="SSHOUT$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
  while [[ "$value" == *"$delim"* ]]; do
    tries=$((tries + 1))
    if ((tries > 5)); then
      echo "Could not choose a GITHUB_OUTPUT delimiter" >&2
      exit 1
    fi
    delim="SSHOUT$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
  done
  {
    printf '%s<<%s\n' "$name" "$delim"
    printf '%s\n' "$value"
    printf '%s\n' "$delim"
  } >> "$GITHUB_OUTPUT"
}

case "$(uname -m)" in
  x86_64 | amd64)
    arch=amd64
    checksum=0fd7807e691a1d419b4693029faa1d6972741ede0cbf729c397823186f854d69
    ;;
  aarch64 | arm64)
    arch=arm64
    checksum=7c54295f1b1856343170add196a648f24658254bc4a51653e01110d1b8c4c24c
    ;;
  *)
    echo "Unsupported architecture: $(uname -m)" >&2
    exit 1
    ;;
esac

version=1.8.1
workdir="$(mktemp -d)"
bin="${workdir}/drone-ssh"
url="https://github.com/appleboy/drone-ssh/releases/download/v${version}/drone-ssh-${version}-linux-${arch}"
curl -fsSL --retry 5 --retry-delay 2 -o "$bin" "$url"
echo "${checksum}  ${bin}" | sha256sum -c -
chmod +x "$bin"

stdout_file="${workdir}/stdout"
stderr_file="${workdir}/stderr"

set +e
INPUT_HOST="$SITEHOST_SSH_HOST" \
  INPUT_PORT="$port" \
  INPUT_USERNAME="$SITEHOST_SSH_USER" \
  INPUT_KEY="$SITEHOST_SSH_PRIVATE_KEY" \
  INPUT_FINGERPRINT="$SITEHOST_SSH_HOST_FINGERPRINT" \
  INPUT_COMMAND_TIMEOUT="$timeout" \
  INPUT_SCRIPT_FILE="$PAYLOAD_PATH" \
  "$bin" >"$stdout_file" 2>"$stderr_file"
status=$?
set -e

if [[ -s "$stderr_file" ]]; then
  cat "$stderr_file" >&2
fi
cat "$stdout_file"

if [[ "$capture" == "true" ]]; then
  if [[ -z "${GITHUB_OUTPUT:-}" ]]; then
    echo "GITHUB_OUTPUT is required when capture_stdout is true" >&2
    exit 1
  fi
  write_multiline_output stdout "$(cat "$stdout_file")"
fi

exit "$status"
