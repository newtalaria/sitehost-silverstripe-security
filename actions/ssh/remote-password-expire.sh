#!/usr/bin/env bash
# Expire every Silverstripe Member password via the app kernel. Read-only aside from the PHP task.
set -euo pipefail
export LC_ALL=C

if [[ -z "${SITEHOST_LIB_LOADED:-}" ]]; then
  # shellcheck disable=SC1091
  source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib.sh"
fi

: "${SITEHOST_APP_PATH:?SITEHOST_APP_PATH is required}"
: "${PASSWORD_EXPIRE_DRY_RUN:?PASSWORD_EXPIRE_DRY_RUN is required}"
PASSWORD_EXPIRE_EXCLUDE_EMAILS="${PASSWORD_EXPIRE_EXCLUDE_EMAILS:-}"
PASSWORD_EXPIRE_ALLOW_SESSIONS_UNTOUCHED="${PASSWORD_EXPIRE_ALLOW_SESSIONS_UNTOUCHED:-false}"

assert_absolute_path "SITEHOST_APP_PATH" "$SITEHOST_APP_PATH"

if [[ ! -d "$SITEHOST_APP_PATH" ]]; then
  echo "App path does not exist: ${SITEHOST_APP_PATH}" >&2
  exit 1
fi

if [[ ! -f "${SITEHOST_APP_PATH}/vendor/autoload.php" ]]; then
  echo "silverstripe_detected=no" >&2
  echo "No vendor/autoload.php under ${SITEHOST_APP_PATH}." >&2
  exit 1
fi

silverstripe_major="unknown"
if [[ -f "${SITEHOST_APP_PATH}/vendor/silverstripe/framework/composer.json" || -f "${SITEHOST_APP_PATH}/composer.lock" ]]; then
  # shellcheck disable=SC2016
  silverstripe_major="$(php -r '
    $major = static function ($v): string {
      $v = ltrim((string) $v, "vVcC");
      return preg_match("/^(\d+)/", $v, $m) ? $m[1] : "";
    };
    $json = $argv[1] . "/vendor/silverstripe/framework/composer.json";
    if (is_file($json)) {
      $j = json_decode((string) file_get_contents($json), true);
      if (is_array($j)) {
        $v = $j["version"] ?? ($j["extra"]["branch-alias"]["dev-main"] ?? "");
        $found = $major($v);
        if ($found !== "") { echo $found; exit; }
      }
    }
    $lock = $argv[1] . "/composer.lock";
    if (is_file($lock)) {
      $data = json_decode((string) file_get_contents($lock), true);
      if (is_array($data)) {
        foreach (["packages", "packages-dev"] as $section) {
          foreach ($data[$section] ?? [] as $package) {
            if (!is_array($package)) { continue; }
            if (($package["name"] ?? "") !== "silverstripe/framework") { continue; }
            $found = $major($package["version"] ?? "");
            if ($found !== "") { echo $found; exit; }
          }
        }
      }
    }
    echo "unknown";
  ' "$SITEHOST_APP_PATH" 2>/dev/null || echo "unknown")"
fi

if [[ "$silverstripe_major" != "4" && "$silverstripe_major" != "5" && "$silverstripe_major" != "unknown" ]]; then
  echo "Unsupported Silverstripe major version: ${silverstripe_major}. Expected 4 or 5." >&2
  exit 1
fi

install_security_php_scripts
trap cleanup_security_php_scripts EXIT

cd "$SITEHOST_APP_PATH"
export PASSWORD_EXPIRE_DRY_RUN PASSWORD_EXPIRE_EXCLUDE_EMAILS PASSWORD_EXPIRE_ALLOW_SESSIONS_UNTOUCHED

if [[ ! -x vendor/bin/sake ]]; then
  echo "vendor/bin/sake is missing. Is this a Silverstripe 4/5 project?" >&2
  exit 1
fi

php "${SECURITY_PHP_DIR}/ExpireAllMemberPasswords.php"
