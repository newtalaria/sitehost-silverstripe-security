#!/usr/bin/env bash
# Prepended onto remote-password-expire.sh. SECURITY_PHP_*_B64 are set before this file is embedded.

install_security_php_scripts() {
  SECURITY_PHP_DIR="$(mktemp -d)"
  if [[ -z "${SECURITY_PHP_SUPPORT_B64:-}" || -z "${SECURITY_PHP_MAIN_B64:-}" ]]; then
    echo "SECURITY_PHP_*_B64 must be set in the SSH payload." >&2
    exit 1
  fi
  if ! echo "$SECURITY_PHP_SUPPORT_B64" | base64 -d > "${SECURITY_PHP_DIR}/ExpireMemberPasswordsSupport.php"; then
    echo "Could not decode the support PHP payload." >&2
    exit 1
  fi
  if [[ -n "${SECURITY_PHP_SESSION_B64:-}" ]]; then
    if ! echo "$SECURITY_PHP_SESSION_B64" | base64 -d > "${SECURITY_PHP_DIR}/ExpireMemberSessionSupport.php"; then
      echo "Could not decode the session PHP payload." >&2
      exit 1
    fi
  fi
  if ! echo "$SECURITY_PHP_MAIN_B64" | base64 -d > "${SECURITY_PHP_DIR}/ExpireAllMemberPasswords.php"; then
    echo "Could not decode the task PHP payload." >&2
    exit 1
  fi
}

cleanup_security_php_scripts() {
  if [[ -n "${SECURITY_PHP_DIR:-}" && -d "$SECURITY_PHP_DIR" ]]; then
    rm -rf -- "$SECURITY_PHP_DIR"
  fi
}
