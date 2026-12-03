#!/usr/bin/env bash
# Fail with the missing SiteHost setting names before SSH is called.
set -euo pipefail

: "${REQUIRE_CONFIG:?REQUIRE_CONFIG is required}"
environment="${DEPLOY_ENVIRONMENT:-this environment}"
missing=0

require_name() {
  local name="$1"
  if [[ -z "${!name:-}" ]]; then
    echo "Missing ${name}. Set it on the ${environment} environment, the repository, or the organisation." >&2
    missing=1
  fi
}

case "$REQUIRE_CONFIG" in
  operate)
    for name in \
      SITEHOST_SSH_PRIVATE_KEY \
      SITEHOST_SSH_HOST \
      SITEHOST_SSH_USER \
      SITEHOST_SSH_HOST_FINGERPRINT \
      SITEHOST_APP_PATH
    do
      require_name "$name"
    done
    if [[ "$missing" -ne 0 ]]; then
      echo "Use a secret for keys and a variable for host, user, and URL. A secret is used when both are set." >&2
      exit 1
    fi
    ;;
  *)
    echo "REQUIRE_CONFIG must be operate" >&2
    exit 1
    ;;
esac