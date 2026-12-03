# SiteHost Silverstripe security

Operational security workflows for Silverstripe sites on SiteHost containers. The first operation forces every **Member** to choose a new password at next login.

Pin `@v1` once this repository is tagged (or pin a commit SHA until then).

Reusable workflow runs check out **this repository** at `github.job_workflow_sha` (the commit of the reusable workflow you pin on `uses: …/password-expire.yml@…`), or `github.sha` when you run **workflow_dispatch** in this repository. Callers do not supply this repository in their own checkout.

SSH, secret names, GitHub environment layout, and variable names match [sitehost-silverstripe](https://github.com/newtalaria/sitehost-silverstripe). Database credentials stay on the container; this toolkit never reads `SS_DATABASE_*` in GitHub Actions.

## What it does

1. SSH to the container with **strict host-key checking** (`SITEHOST_SSH_HOST_FINGERPRINT` / appleboy `fingerprint`). `StrictHostKeyChecking` is never disabled.
2. Detect the Silverstripe install path and major version (4 or 5) from `SITEHOST_APP_PATH` and `vendor/silverstripe/framework`.
3. Bootstrap the site's own PHP kernel and ORM (no workflow-level database credentials).
4. Report whether **`PasswordExpirationMiddleware`** is present in the Director middleware stack (`password_expiration_middleware=enabled|disabled|unavailable|unknown` in the summary).
5. Set `PasswordExpiry` in the past for each Member (optional email exclusions), with per-member **try/catch** and a `members_failed` count.
6. Remove **RememberLoginHash** rows only for Members that were expired (excluded operators keep remember-me tokens).
7. **Invalidate active PHP sessions** when the handler is file-based: delete `sess_*` files under the effective `session.save_path` (including `N;MODE;/path` ini form), Silverstripe `Session.session_store_path`, and `SS_SESSION_SAVE_PATH` / `PHP_SESSION_SAVE_PATH` when set.
8. For **Redis, database, or other non-file** session handlers, set `session_invalidation_supported=false` and **fail a live run** unless `allow_sessions_untouched` is true.
9. Re-query counts and print verification (fails if `members_failed` > 0 or sessions could not be cleared on a live run).
10. Write a job summary with counts only (no passwords, hashes, tokens, or member emails).

**Session clearing logs everyone out**, including Members listed in `exclude_emails`. Exclusions only skip password expiry and remember-me removal for those accounts.

## PasswordExpirationMiddleware (recommended)

On Silverstripe **4.13+** and **5**, enable `SilverStripe\Security\PasswordExpirationMiddleware` in the Director middleware stack (included by default in framework `coresecurity` config). It forces members with expired passwords to change password or de-authenticates them on **every request**, not only at login.

Each run reports `password_expiration_middleware` in the job summary. If it is `disabled` or `unavailable`, enable it in the site project before relying on this workflow alone after a breach.

## Setup

Use the same organisation secrets, organisation variables, and per-container GitHub environments as the deploy action. See the [sitehost-silverstripe README](https://github.com/newtalaria/sitehost-silverstripe#2-organisation-variables) for SSH user setup and stack id.

### Secrets and variables Heath needs

| Name | Kind | Scope | Purpose |
| --- | --- | --- | --- |
| `SITEHOST_SSH_PRIVATE_KEY` | Secret | Organisation (or repo) | Actions login private key |
| `SITEHOST_SSH_HOST` | Variable | Organisation | SSH host |
| `SITEHOST_SSH_HOST_FINGERPRINT` | Variable | Organisation | Pinned host key (`SHA256:…`) |
| `SITEHOST_SSH_PORT` | Variable | Organisation | Optional; default `22` |
| `SITEHOST_SSH_USER` | Variable | Environment | Container SSH user |
| `SITEHOST_CONTAINER` | Variable | Environment | Hostname in SiteHost panel |
| `SITEHOST_STACK` | Variable | Environment | Stack id from the container |
| `SITEHOST_APP_PATH` | Variable | Environment | Optional; default `/container/application` |
| `SITEHOST_CLIENT_ID` | Variable | Environment | Optional for this workflow |
| `SITEHOST_SERVER` | Variable | Environment | Optional for this workflow |
| `SITEHOST_SITE_URL` | Variable | Environment | Optional for this workflow |

Add **reviewers** on GitHub environments such as `production` before running a live expiry.

## Run from this repository

Actions → **Force password change** → Run workflow.

| Input | Default | Notes |
| --- | --- | --- |
| `environment` | (required) | GitHub environment name |
| `dry_run` | `true` | Counts only; no writes |
| `confirm` | empty | Must equal `environment` when `dry_run` is false |
| `exclude_emails` | empty | Skips password expiry and remember-me for those accounts (sessions still cleared) |
| `allow_sessions_untouched` | `false` | Allow live run when sessions are not stored on disk |

Always run with `dry_run: true` first.

## Call from a site repository

### Reusable workflow

Use the same ref on the workflow pin (`@v1` or a commit SHA). The called workflow checks out this repository at that commit before SSH runs.

```yaml
name: Force password change

on:
  workflow_dispatch:
    inputs:
      environment:
        description: Container
        type: choice
        required: true
        options:
          - test
          - production
      dry_run:
        type: boolean
        default: true
      confirm:
        description: Type the environment name for a live run
        type: string
        required: false
      exclude_emails:
        description: Emails to keep logged in (password only; sessions still cleared)
        type: string
        required: false
      allow_sessions_untouched:
        type: boolean
        default: false

permissions:
  contents: read

jobs:
  expire:
    uses: newtalaria/sitehost-silverstripe-security/.github/workflows/password-expire.yml@v1
    with:
      environment: ${{ inputs.environment }}
      dry_run: ${{ inputs.dry_run }}
      confirm: ${{ inputs.confirm }}
      exclude_emails: ${{ inputs.exclude_emails }}
      allow_sessions_untouched: ${{ inputs.allow_sessions_untouched }}
    secrets:
      SITEHOST_SSH_PRIVATE_KEY: ${{ secrets.SITEHOST_SSH_PRIVATE_KEY }}
```

### Composite action

Set SiteHost variables on the job `env` (same names as the deploy workflow), then:

```yaml
jobs:
  expire:
    runs-on: ubuntu-latest
    environment: ${{ inputs.environment }}
    env:
      SITEHOST_SSH_PORT_RAW: ${{ vars.SITEHOST_SSH_PORT }}
      SITEHOST_SSH_HOST_RAW: ${{ vars.SITEHOST_SSH_HOST }}
      SITEHOST_SSH_USER_RAW: ${{ vars.SITEHOST_SSH_USER }}
      SITEHOST_SSH_HOST_FINGERPRINT_RAW: ${{ vars.SITEHOST_SSH_HOST_FINGERPRINT }}
      SITEHOST_SSH_PRIVATE_KEY_RAW: ${{ secrets.SITEHOST_SSH_PRIVATE_KEY }}
      SITEHOST_APP_PATH: ${{ vars.SITEHOST_APP_PATH || '/container/application' }}
    steps:
      - uses: newtalaria/sitehost-silverstripe-security/actions/password-expire@v1
        with:
          environment: ${{ inputs.environment }}
          dry_run: "true"
          exclude_emails: ${{ inputs.exclude_emails }}
```

## Caveats

- **Custom authenticators** or a bespoke front-end login may not honour `PasswordExpiry` or `PasswordExpirationMiddleware`. After a live run, test login flows on each site.
- **`PasswordExpirationMiddleware`** should stay enabled on 4.13+ / 5. The summary reports its status each run.
- **File session clearing** removes every `sess_*` file under the resolved save path, which ends all browser sessions (including excluded operators).
- **Redis / database session stores** are not cleared automatically. Use `allow_sessions_untouched` only when you accept leaving active sessions valid until they expire naturally.
- This is a disruptive incident-response control. Coordinate with site owners and use `dry_run` plus environment reviewers.

## Development

```bash
bash test/run.sh
shellcheck actions/ssh/*.sh
php -l php/*.php
actionlint .github/workflows/*.yml
```