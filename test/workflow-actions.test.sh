#!/usr/bin/env bash
# Reusable workflows must resolve actions in this repository, not the caller workspace.
set -euo pipefail

workflow=".github/workflows/password-expire.yml"
if [[ ! -f "$workflow" ]]; then
  echo "Missing ${workflow}" >&2
  exit 1
fi

if grep -Eq 'uses:[[:space:]]*\./actions/ssh' "$workflow"; then
  echo "${workflow} must not use ./actions/ssh (caller workspace)." >&2
  exit 1
fi

if ! grep -q '_sitehost-silverstripe-security/actions/ssh' "$workflow"; then
  echo "${workflow} must use checkout-backed ./_sitehost-silverstripe-security/actions/ssh." >&2
  exit 1
fi

if ! grep -q 'github.workflow_sha' "$workflow"; then
  echo "${workflow} must checkout this repository at github.workflow_sha." >&2
  exit 1
fi

echo "workflow action path checks passed"