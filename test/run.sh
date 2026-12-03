#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
php "${root}/test/expire-support.test.php"
php "${root}/test/remember-hash-verify.test.php"
bash "${root}/test/guard.test.sh"
bash "${root}/test/workflow-actions.test.sh"
echo "All tests passed."