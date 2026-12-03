# SiteHost Silverstripe security

Operational security workflows for Silverstripe sites on SiteHost containers. The first operation forces every **Member** to choose a new password at next login.

Pin `@v1` once this repository is tagged.

SSH, secret names, GitHub environment layout, and variable names match [sitehost-silverstripe](https://github.com/newtalaria/sitehost-silverstripe). Database credentials stay on the container; this toolkit never reads `SS_DATABASE_*` in GitHub Actions.

## What it does

1. SSH to the container with **strict host-key checking** (`SITEHOST_SSH_HOST_FINGERPRINT` / appleboy `fingerprint`). `StrictHostKeyChecking` is never disabled.
2. Detect the Silverstripe install path and major version (4 or 5) from `SITEHOST_APP_PATH` and `vendor/silverstripe/framework`.
3. Bootstrap the site's own PHP kernel and ORM (no workflow-level database credentials).
4. Set `PasswordExpiry` in the past for each Member (optional email exclusions).
5. Clear all **RememberLoginHash** rows and invalidate per-member auto-login / temp ID fields the framework stores on **Member**.
6. Re-query counts and print a verification result.
7. Write a job summary with counts only (no passwords, hashes, tokens, or member emails).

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

This repository's own **workflow_dispatch** form uses a `environment` input that must match an existing GitHub environment name (for example `test` or `production`).

## Run from this repository

Actions → **Force password change** → Run workflow.

| Input | Default | Notes |
| --- | --- | --- |
| `environment` | (required) | GitHub environment name |
| `dry_run` | `true` | Counts only; no writes |
| `confirm` | empty | Must equal `environment` when `dry_run` is false |
| `exclude_emails` | empty | Operator or break-glass accounts |

Always run with `dry_run: true` first.

## Call from a site repository

### Reusable workflow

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
        description: Emails to keep logged in
        type: string
        required: false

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
- **`PasswordExpirationMiddleware`** (Silverstripe 4.13+) redirects or de-authenticates users with expired passwords on normal web requests. Ensure middleware is enabled and that the change-password URL is configured when the CMS expects it.
- **Active PHP sessions** may persist until the next request; middleware then treats the member as expired. Remember-me cookies are cleared when **RememberLoginHash** rows are removed.
- Excluded members keep their current password and sessions.
- This is a disruptive incident-response control. Coordinate with site owners and use `dry_run` plus environment reviewers.

## Development

```bash
bash test/run.sh
shellcheck actions/ssh/*.sh
php -l php/*.php
actionlint .github/workflows/*.yml
```