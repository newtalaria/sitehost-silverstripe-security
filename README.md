# SiteHost Silverstripe security

Operational security workflows for Silverstripe sites on [SiteHost](https://sitehost.nz) containers. The first operation forces every Member to choose a new password the next time they log in.

Use it after a security incident: a leaked database, a stolen admin session, a compromised laptop, or any case where existing passwords and remembered logins can no longer be trusted. It does not rotate database passwords, rewrite user content, or print member data. It marks accounts so Silverstripe rejects the current password, drops remember-me tokens for the accounts it expires, and (when sessions live on disk) deletes the session files so browsers have to log in again.

Database credentials stay on the container. The workflow never reads `SS_DATABASE_*` in GitHub Actions. PHP boots the site's own Silverstripe kernel and uses whatever database configuration that site already has.

Call it at `@v1`. That lightweight tag moves to the latest non-breaking commit on `main`. A breaking change is published as `v2` and does not move `v1`. To freeze one revision, pin a commit SHA and set `toolkit_ref` to the same SHA. This repository has to stay **public**: a private repository cannot be called as a reusable workflow from another organisation (GitHub reports `workflow was not found`).

SSH setting names match [sitehost-silverstripe](https://github.com/newtalaria/sitehost-silverstripe).

## What it does, and why

Silverstripe stores a Member password hash and an optional `PasswordExpiry` date. When that date is in the past, `Member::isPasswordExpired()` is true. On Silverstripe 4.13+ and 5, `PasswordExpirationMiddleware` checks that on every request, not only at the login form. Remember-me cookies are rows in `RememberLoginHash`. Browser sessions are PHP session files named `sess_*` when the save handler is the file handler.

A password reset in the admin UI does not cover every account, does not clear every remember-me row, and does not end sessions that are already open. This workflow does those three things in one pass, from the site's own code, and prints only counts.

The run is deliberately disruptive. Everyone who is not excluded must set a new password. File-based session clearing logs **everyone** out, including excluded operators, because session files are not labelled by member. Coordinate with the site owner. Dry-run first.

## Architecture

Two ways to start the same workflow file, `.github/workflows/password-expire.yml`:

- **`workflow_call`** from a site repository. The site repo holds a short caller workflow. It does not vendor this toolkit.
- **`workflow_dispatch`** from the Actions tab of this repository (or from a caller that itself uses `workflow_dispatch`).

A called workflow does not automatically have this repository checked out. `uses: ./actions/ssh` would point at the **caller** workspace. The expire job checks this repository out itself, into `_sitehost-silverstripe-security`, at `toolkit_ref` (default `v1`), then runs `./_sitehost-silverstripe-security/actions/ssh`.

`actions/ssh` is a composite action with three scripts:

| `script` input | Where it runs |
| --- | --- |
| `configure-env.sh` | On the runner. Trims SiteHost settings and writes them to `GITHUB_ENV`. The private key is masked and stored as a multiline value with its own random delimiter. |
| `require-config.sh` | On the runner. Fails if the SSH host, user, key, fingerprint, or app path is missing. |
| `remote-password-expire.sh` | On the container, over SSH. |

For the remote script the action builds one payload:

1. `lib.sh` (absolute-path checks). A newline is added after the file.
2. `export NAME=%q` for each name in `env_names`. Values are shell-quoted, so spaces, quotes, and newlines in `exclude_emails` stay inside the assignment.
3. Three `printf %q` assignments holding base64 of `php/ExpireMemberPasswordsSupport.php`, `php/ExpireMemberSessionSupport.php`, and `php/ExpireAllMemberPasswords.php`.
4. `remote-password-expire-payload.sh`, which decodes those blobs into a temporary directory on the container. A newline is added after the file.
5. `remote-password-expire.sh`. A newline is added after the file.

The joined body is checked with `bash -n`, base64-encoded, and written as **one line**:

```text
/bin/bash -c 'set -o pipefail; printf %s <base64> | base64 -d | /bin/bash'
```

That file is the SSH command. [drone-ssh 1.8.1](https://github.com/appleboy/drone-ssh/releases/tag/v1.8.1) (the client inside [appleboy/ssh-action v1.2.2](https://github.com/appleboy/ssh-action/commit/2ead5e36573f08b82fbfce1504f1a4b05a647c6f), commit `2ead5e36573f08b82fbfce1504f1a4b05a647c6f`) receives it as the script file — the input ssh-action calls `script_path` — and passes the whole file to a single SSH exec. One line stays one command even if a client also splits the file on newlines. The remote bash decodes the body and runs it. The script refuses to connect unless `SITEHOST_SSH_HOST_FINGERPRINT` is set. drone-ssh compares the server host key to that SHA256 fingerprint and closes the connection on a mismatch. Host-key checking is not turned off.

On the container the script checks `SITEHOST_APP_PATH`, requires `vendor/autoload.php` and an executable `vendor/bin/sake`, reads the Silverstripe major version from `vendor/silverstripe/framework/composer.json` when that file exists, then runs `php ExpireAllMemberPasswords.php`. That PHP file loads the site's `vendor/autoload.php` and boots `SilverStripe\Core\CoreKernel` in the application directory. Queries go through the site's ORM. GitHub never sees a database password.

Stdout is captured by this action, not by ssh-action's `capture_stdout`. See [Troubleshooting](#troubleshooting) for the `EOF` delimiter bug that input hits when the remote command fails.

## What happens to members

For each `Member`, the task classifies the email against `exclude_emails` (comma, whitespace, or newline separated; comparison is case-insensitive).

**Not excluded**

- `PasswordExpiry` is set to yesterday (site-local `Y-m-d`). Silverstripe treats a date on or before today as expired.
- `AutoLoginHash` is cleared and `AutoLoginExpired` is set to `2000-01-01 00:00:00`. If the Member class has `regenerateTempID()`, that runs too.
- The member is written inside its own try/catch. A failure increments `members_failed` and the loop continues. The log line is `member_write_failed=1` with no email address.
- `RememberLoginHash` rows are removed unless the `MemberID` is an excluded member. That includes rows for expired members and orphaned rows whose member no longer exists (`MemberID` missing or not in the Member table). Excluded members keep their remember-me rows.

**Excluded**

- Password expiry is not changed.
- Remember-me rows for that member are not removed.
- They are still logged out when session files are deleted. Exclusion is not "keep this person signed in".

**Sessions**

The task reads PHP `session.save_handler` and the Silverstripe session save handler class.

- **File handler.** Supported. It resolves the directory from `session.save_path` (including the `N;MODE;/path` form), then `Session.session_store_path` when set, then `SS_SESSION_SAVE_PATH` or `PHP_SESSION_SAVE_PATH`. It counts files whose names start with `sess_` under that tree. A live run deletes them. A dry run only counts. `sessions_cleared` is that count. `session_handler=files` and `session_invalidation_supported=true`.
- **Redis, database, memcached, or another non-file handler.** Files are not a complete record of who is logged in, so the task does not pretend to clear them. `session_invalidation_supported=false` and `session_handler` is `redis`, `database`, `memcached`, `custom`, or `unknown`. A **live** run fails verification unless `allow_sessions_untouched` is true. Set that only when you accept that existing sessions keep working until they expire on their own. A dry run does not fail for this; it reports the flag so you can see it before a live run.

**`PasswordExpirationMiddleware`**

The task does not edit project config. It reports whether `SilverStripe\Security\PasswordExpirationMiddleware` is on the Director middleware stack. That stack is an Injector property of `Director`, not `Director::config()`. The check reads `Injector::inst()->get(Director::class)->getMiddlewares()` and, if that list is empty, the Director service spec (`properties.Middlewares`).

Enable it in `app/_config/password-expiry.yml`:

```yaml
SilverStripe\Core\Injector\Injector:
  SilverStripe\Control\Director:
    properties:
      Middlewares:
        PasswordExpirationMiddleware: '%$SilverStripe\Security\PasswordExpirationMiddleware'
SilverStripe\Security\PasswordExpirationMiddleware:
  default_redirect: /Security/changepassword
```

| `password_expiration_middleware` | Meaning |
| --- | --- |
| `enabled` | The middleware is listed or instantiated. Expired members are pushed to change password (or logged out) on each request. |
| `disabled` | The class exists but is not in the stack. Expiry is enforced at login only, unless the project added its own check. |
| `unavailable` | The class is not in this Silverstripe version (older than 4.13). |
| `unknown` | The stack could not be read. |

On 4.13+ and 5, enable the middleware (it is part of the framework `coresecurity` config) before you rely on this workflow after a breach. The job summary repeats the value and calls out `disabled` and `unavailable`.

**Versions**

Silverstripe 4 and 5 are the supported majors. Before PHP boots, the shell reads the major from `vendor/silverstripe/framework/composer.json` and, when that file has no numeric version, from `silverstripe/framework` in `composer.lock`. It uses that only to stop on a major other than 4 or 5. The reported `silverstripe_major` is the leading number of `silverstripe_version` (so `5.3.24` is major `5`). `unknown` is allowed through to the kernel boot, which still has to be a real 4 or 5 project (`vendor/bin/sake` and the autoloader).

**Dry run**

`dry_run: true` (the default) writes nothing. It still counts members, exclusions, remember-me rows that *would* be removed (expired members and orphans), and `sess_*` files that *would* be deleted. `verification_passed` is true on a dry run that reaches the report. A live run re-reads members and remember-me rows afterwards. The rows that should be gone are every `RememberLoginHash` whose member is not excluded. Rows that should remain are exactly the excluded members' rows, counted before deletion. Verification fails when the counts after the run do not match that, when any write failed, when `members_expired` is not `members_found - members_excluded`, when a non-excluded member is not password-expired, or when sessions are unsupported and `allow_sessions_untouched` is not set. `sessions_cleared=0` with the file handler is a pass: there were no `sess_*` files. Each failed check is printed as `verification_failures`, for example `remember_hashes_remaining:1`. Tokens are counts only. A failed live verification exits non-zero. The job summary step also exits non-zero in that case.

A second live run, after every non-excluded password is already expired and the extra remember-me rows are already gone, changes the same fields again and passes. It does not treat "already expired" or "no session files" as a failure.

## Output is counts only

Stdout is `key=value` lines. There are no passwords, hashes, tokens, emails, or names. The job summary copies those lines into a table. Keys:

| Key | Meaning |
| --- | --- |
| `silverstripe_major` | `4`, `5`, or `unknown`. Leading number of `silverstripe_version` (`5.3.24` is `5`). |
| `silverstripe_version` | Framework version string the PHP task detected, or `unknown` |
| `dry_run` | `true` or `false` |
| `members_found` | Members in the database |
| `members_expired` | Members whose password was (or would be) expired |
| `members_excluded` | Members skipped because of `exclude_emails` |
| `members_failed` | Members whose `write()` threw |
| `remember_hashes_before` | `RememberLoginHash` rows before the run |
| `remember_hashes_cleared` | Rows removed, or that a live run would remove. Includes orphans, not only rows for members expired in this run. |
| `sessions_cleared` | `sess_*` files deleted, or that a live run would delete |
| `session_handler` | `files`, `redis`, `database`, `memcached`, `custom`, or `unknown` |
| `session_invalidation_supported` | `true` only for the file handler |
| `password_expiration_middleware` | `enabled`, `disabled`, `unavailable`, or `unknown` |
| `verification_failures` | Empty when the live checks passed. Otherwise comma-separated `check:count` tokens, such as `remember_hashes_remaining:1`. No emails or other member data. |
| `verification_passed` | `true` or `false` |

`members_expired` on a dry run is how many members *would* be expired. It is not a write.

## Setup

Do this once per organisation, then once per container environment (`test`, `production`, and any other GitHub environment you name).

### Repository visibility

Leave **this** repository public. Site repositories call `.github/workflows/password-expire.yml` across org boundaries. GitHub only resolves that call when the called workflow is public (or the caller is the same repository). A private toolkit produces `workflow was not found` even when the caller can otherwise see the repo.

### Organisation secret

Create an organisation secret named `SITEHOST_SSH_PRIVATE_KEY`. Value is the PEM private key that GitHub Actions uses to SSH to containers. Grant it to the site repositories that will call the workflow (or to all repositories, if that is your org policy). The caller must pass it through explicitly:

```yaml
secrets:
  SITEHOST_SSH_PRIVATE_KEY: ${{ secrets.SITEHOST_SSH_PRIVATE_KEY }}
```

Reusable workflows do not see the caller's secrets unless the caller passes them (or uses `secrets: inherit`).

### Organisation variables

| Variable | Purpose |
| --- | --- |
| `SITEHOST_SSH_HOST` | SSH hostname or IP of the container host |
| `SITEHOST_SSH_HOST_FINGERPRINT` | Host key fingerprint, exactly `SHA256:` plus the OpenSSH SHA256 fingerprint. drone-ssh rejects any other key. |
| `SITEHOST_SSH_PORT` | SSH port. Optional. The action uses `22` when this is empty. |

These are the same for every container on a host. Override them on a single environment only when that container really differs.

### Per-environment variables

Create a GitHub environment per container. The name is what you pass as the `environment` input (`test`, `production`, …). On each environment set:

| Variable | Purpose |
| --- | --- |
| `SITEHOST_SSH_USER` | SSH user for that container |
| `SITEHOST_CONTAINER` | Container hostname shown in the SiteHost panel |
| `SITEHOST_STACK` | Stack id of that container |
| `SITEHOST_APP_PATH` | Absolute path of the Silverstripe project on the container. Optional. Default `/container/application`. |

Environment variables override organisation variables of the same name. `SITEHOST_SSH_USER` should be set on the environment, not once for the whole org, because each container has its own user.

The workflow also reads `SITEHOST_CLIENT_ID`, `SITEHOST_SERVER`, and `SITEHOST_SITE_URL` when they exist (same names as the deploy action). Password expiry does not require them.

### Production reviewers

On the `production` environment, enable **required reviewers**. The expire job declares `environment: ${{ inputs.environment }}`, so GitHub pauses the job until a reviewer approves. That pause happens for a dry run on `production` as well as a live run. The guard job (confirmation phrase, environment-name shape) runs **before** the environment job, so a bad `confirm` fails without waiting for a reviewer.

`test` can have no reviewers so a dry run is fast. Do not remove reviewers from `production` to "just check something".

### Where the settings are read

`configure-env.sh` maps the `*_RAW` SSH values onto `SITEHOST_SSH_HOST`, `SITEHOST_SSH_USER`, `SITEHOST_SSH_PORT`, `SITEHOST_SSH_HOST_FINGERPRINT`, and `SITEHOST_SSH_PRIVATE_KEY`. `require-config.sh` (`REQUIRE_CONFIG=operate`) then requires the key, host, user, fingerprint, and app path. A missing fingerprint is a hard failure on purpose: without it, drone-ssh would skip host-key verification.

## Caller workflow

Put this file in the site repository, for example `.github/workflows/force-password-change.yml`.

The recommended ref is `@v1`. Do not pass `toolkit_ref`. Each push to `main` in this repository force-moves the lightweight `v1` tag onto that commit (`.github/workflows/release-v1.yml`). `v1` tracks the latest non-breaking `main`. A breaking change is released as `v2` and leaves `v1` where it is. Callers move to it by changing `@v1` to `@v2` when they are ready.

`uses: …@v1` selects the workflow file on that tag. `toolkit_ref` defaults to `v1`, so the checkout of `actions/ssh` and the PHP files is the same commit. Omitting `toolkit_ref` is what keeps those two in step. `github.sha` inside the called workflow is the **caller** commit, and `github.job_workflow_sha` has been empty on calls we actually ran. Checking this repository out at the caller's SHA fails with `not our ref`. The default `v1` checkout is what avoids that.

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
        description: Report counts only when true.
        type: boolean
        required: true
        default: true
      confirm:
        description: Type the environment name to run for real when dry_run is false.
        type: string
        required: false
        default: ""
      exclude_emails:
        description: Member emails to leave unchanged (comma or newline separated). Sessions are still cleared.
        type: string
        required: false
        default: ""
      allow_sessions_untouched:
        description: Allow a live run when sessions are not stored on disk.
        type: boolean
        required: true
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

To freeze a site on one revision instead of following `v1`, pin a full commit SHA in **both** places. `uses: …@<commit-sha>` selects the workflow file. `toolkit_ref` selects the checkout of `actions/ssh` and the PHP. If they differ, the guard you read and the PHP that runs are not the same revision.

```yaml
jobs:
  expire:
    uses: newtalaria/sitehost-silverstripe-security/.github/workflows/password-expire.yml@<commit-sha>
    with:
      environment: ${{ inputs.environment }}
      dry_run: ${{ inputs.dry_run }}
      confirm: ${{ inputs.confirm }}
      exclude_emails: ${{ inputs.exclude_emails }}
      allow_sessions_untouched: ${{ inputs.allow_sessions_untouched }}
      toolkit_ref: <commit-sha>
    secrets:
      SITEHOST_SSH_PRIVATE_KEY: ${{ secrets.SITEHOST_SSH_PRIVATE_KEY }}
```

Replace both copies of `<commit-sha>` with the same 40-character SHA (`git rev-parse HEAD` on the commit you want). A short SHA is easy to mistype twice.

Running **Force password change** from the Actions tab of **this** repository uses the workflow file on the branch you pick in the UI. `toolkit_ref` defaults to `v1`. Leave it at that default to follow the tag, or type a SHA when the checkout must be that commit.

There is also a composite action at `actions/password-expire` for a job that already checked this repository out and already exported the SiteHost variables. Prefer the reusable workflow above for site repositories. The composite action resolves `./actions/ssh` from whatever repo the job checked out, which is the wrong repo if you have not checked out this toolkit.

## Inputs, secrets, and variables

| Name | Kind | Where it is set | Required | What it does |
| --- | --- | --- | --- | --- |
| `environment` | workflow input | caller `with:` | yes | GitHub environment name. Must match `[A-Za-z0-9][A-Za-z0-9_.-]{0,62}`. Selects variables, secrets, and required reviewers. |
| `dry_run` | workflow input | caller `with:` | no, default `true` | `true`: count only, no database or session writes. `false`: expire passwords. |
| `confirm` | workflow input | caller `with:` | when `dry_run` is false | Must equal `environment` exactly. A live run with any other value stops in the guard job. |
| `exclude_emails` | workflow input | caller `with:` | no | Emails to skip for password expiry and remember-me removal. Comma, space, or newline separated. |
| `allow_sessions_untouched` | workflow input | caller `with:` | no, default `false` | Live runs only. Allow success when sessions are not files on disk. |
| `toolkit_ref` | workflow input | caller `with:` | no, default `v1` | Git ref of **this** repository to check out for `actions/ssh` and the PHP files. Leave it unset when `uses` is `@v1`. Set a full SHA, the same as the `uses` pin, to freeze a revision. |
| `SITEHOST_SSH_PRIVATE_KEY` | secret | organisation, passed by the caller | yes | Actions SSH private key. |
| `SITEHOST_SSH_HOST` | variable | organisation | yes | SSH host. |
| `SITEHOST_SSH_HOST_FINGERPRINT` | variable | organisation | yes | `SHA256:…` host key fingerprint. |
| `SITEHOST_SSH_PORT` | variable | organisation | no, default `22` | SSH port. |
| `SITEHOST_SSH_USER` | variable | environment | yes | Container SSH user. |
| `SITEHOST_CONTAINER` | variable | environment | yes for a real site | Container hostname in the SiteHost panel. Recorded for the same layout as deploy. |
| `SITEHOST_STACK` | variable | environment | yes for a real site | Stack id from the container. |
| `SITEHOST_APP_PATH` | variable | environment | no, default `/container/application` | Absolute path of the Silverstripe install on the container. Must exist, must not contain `..`, and must contain `vendor/autoload.php` and `vendor/bin/sake`. |

## Runbook

Do these in order. Do not start with production.

1. **Dry run on test.** In the site repository, Actions → Force password change. Set `environment` to `test`, leave `dry_run` checked, leave `confirm` empty, leave `allow_sessions_untouched` off. Add `exclude_emails` only if you already know accounts that must keep their current password (break-glass operators). Run it.
2. **Read the summary.** `dry_run=true`, `verification_passed=true`, `members_failed=0`. `members_found` should match the number of Member rows you expect. `members_expired` plus `members_excluded` should equal `members_found`. Note `session_handler` and `password_expiration_middleware`. If the handler is `redis` or `database`, a later live run will fail until you either move sessions to files or pass `allow_sessions_untouched` and accept leftover sessions. If the middleware is `disabled` or `unavailable`, enable it on the site before you treat expiry as enforced on every request.
3. **Live run on test.** Run the workflow again with `environment=test`, `dry_run` unchecked, and `confirm` set to exactly `test`. Wait until it finishes green and `verification_passed=true`. `members_expired` should match the dry-run count.
4. **Prove a login forces a reset.** Open the test site in a browser that has never logged in (or a private window). Sign in as a non-excluded Member with the old password. Silverstripe must demand a new password (or refuse the session) rather than land in the CMS or the front end as that member. Repeat for an excluded email if you set any: that account should still have its old password, but its previous browser session should be gone when sessions are file-based. Sign in again with the old password and confirm you are not asked to change it.
5. **Production, dry run then live.** Run a dry run with `environment=production`. Required reviewers have to approve even the dry run. Compare counts with what you saw on test (totals differ; the shape of the report should not). Then run live with `dry_run` off and `confirm` set to exactly `production`. Reviewers approve again. After it is green, repeat the login check on production with an account you can reset afterwards.

If the live test run is wrong, stop. Do not "fix it forward" on production. `PasswordExpiry` can be cleared in the CMS for a single member; remember-me rows and deleted session files are not restored by this workflow.

## Safety model

- **Default is a dry run.** Forgetting `confirm` cannot write, because a live run also requires `confirm` to equal the environment name. The guard job checks that before SSH.
- **Counts only.** The PHP task prints the keys in the table above and nothing else. Member `write()` errors are a fixed string, not the exception text (exceptions can contain emails or SQL).
- **Fingerprint pin.** The SSH client aborts when the server key does not match `SITEHOST_SSH_HOST_FINGERPRINT`. There is no input that disables the check.
- **Environment reviewers.** `production` should require a human approval. The workflow cannot bypass an environment protection rule.
- **Excluded emails are narrow.** They skip password expiry and remember-me deletion for those accounts. They do not skip session-file deletion.
- **Non-file sessions fail closed** on a live run unless `allow_sessions_untouched` is explicitly true.
- **One run per environment at a time.** The concurrency group is this toolkit, the caller repository, and the environment name. A second run waits; it does not cancel the first.

## Troubleshooting

### `workflow was not found`

GitHub could not load the reusable workflow. For a caller in another organisation this means **this repository is private** (or the `uses` path/ref is wrong). Reusable workflows are visible across orgs only when the called repository is public. Make this repository public, check the path is `newtalaria/sitehost-silverstripe-security/.github/workflows/password-expire.yml`, and check the commit exists on the remote. Do not "fix" it by copying the workflow into the site repo: the next step would still need this toolkit's `actions/ssh`.

### `./actions` resolves to the caller

An early version of the workflow used `uses: ./actions/ssh`. In a `workflow_call`, `./` is the **caller** repository. The job then failed looking for an action the site repo does not have, or it ran a different `actions/ssh` that happened to be there. The workflow now checks this repository out to `_sitehost-silverstripe-security` and uses `./_sitehost-silverstripe-security/actions/ssh`. The workflow file must keep that prefix. A local `./actions/ssh` in the caller is not this toolkit.

### `not our ref`

`github.job_workflow_sha` was empty on the called job, so a checkout ref of `github.job_workflow_sha || github.sha` became `github.sha`. That SHA belongs to the caller repository. `actions/checkout` of **this** repository at the caller's commit fails because the object is not in this repo (the message you see is `not our ref`). `github.workflow_sha` is the wrong context for the same reason: it follows the caller workflow file.

The workflow no longer reads those contexts. Checkout uses `inputs.toolkit_ref`, which defaults to `v1`. A caller of `@v1` that omits `toolkit_ref` checks out that same tag. For a strict pin, set `toolkit_ref` to the same full SHA as `uses: …@SHA`.

### `/bin/bash: line 115: syntax error: unexpected end of file`

drone-ssh ran the payload, the inner bash decoded it, and the decoded script was not valid. Exit status from that bash was 2. The next line in the log was often:

```text
Unable to process file command 'output' successfully. Invalid value. Matching delimiter not found 'EOF'
```

Those are two separate bugs.

**The syntax error.** `lib.sh` and `remote-password-expire-payload.sh` ended on the closing `}` of a function and did not end with a newline. The payload is those files concatenated with the base64 assignments and `remote-password-expire.sh`. Without a newline, the next file starts on the same line as `}`. Bash only treats `}` as the end of a function when it is its own word, so both functions stayed open. `bash -n` then reported `line 115: syntax error: unexpected end of file` (the line count of that joined script). Each part is now written with a trailing newline, including when the source file already has one, and `bash -n` runs on the joined body before anything is sent.

**The `EOF` error.** appleboy/ssh-action v1.2.2 captures stdout like this:

```bash
echo 'stdout<<EOF' >> "$GITHUB_OUTPUT"
drone-ssh | tee -a "$GITHUB_OUTPUT"
echo 'EOF' >> "$GITHUB_OUTPUT"
```

The entrypoint uses `set -e` and `pipefail`. When drone-ssh exits non-zero (the syntax error, or any later real failure), the shell exits before `echo 'EOF'`. GitHub reads `stdout<<EOF` with no closing line and reports `Matching delimiter not found 'EOF'`. That message replaces the remote error as the thing people see. A fixed delimiter also breaks if a line of output is exactly `EOF`.

This action does not use that input. It runs drone-ssh 1.8.1 itself, then writes `stdout` to `GITHUB_OUTPUT` with a random `SSHOUT…` delimiter. The closing delimiter is written before the step returns the remote status, so a failed remote command still leaves a valid output and the log still shows the remote error.

## How versions move

Callers of `@v1` do not repin. Merge to `main` in this repository. `.github/workflows/release-v1.yml` runs `git tag -f v1 $GITHUB_SHA` and `git push -f origin refs/tags/v1`, so the lightweight `v1` tag points at that commit. The next run of a caller that uses `@v1` and does not set `toolkit_ref` loads that workflow file and checks out that same commit.

`v1` is the non-breaking line. A breaking change does not move `v1`. It is published as `v2`. Callers stay on `@v1` until they choose to change the `uses` ref to `@v2`.

To freeze a site on one revision instead of following `v1`:

1. Choose the full SHA (`git rev-parse HEAD` on that commit, or copy it from the commit page). Read the diff. This toolkit changes production passwords.
2. In the site repository, set `uses: …password-expire.yml@<sha>` and `toolkit_ref: <sha>` to that same SHA. Do not update only one of them.
3. Open a pull request. Dry-run on test before any live run. Confirm the summary still shows `dry_run=true` and a sensible `members_found`.

A caller pinned to a SHA does not move when `v1` moves. That is the point of the SHA.

## Development

From a clone:

```bash
shellcheck actions/ssh/*.sh
shellcheck --severity=warning test/*.sh
php -l php/*.php
actionlint .github/workflows/*.yml
bash test/run.sh
```

`bash test/run.sh` runs the PHP fixture tests, the guard checks, and the workflow path checks. It does not SSH anywhere.
