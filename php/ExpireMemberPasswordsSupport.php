<?php

declare(strict_types=1);

/**
 * Pure helpers for parsing inputs. No Silverstripe dependency so unit tests stay cheap.
 */
final class ExpireMemberPasswordsSupport
{
    /**
     * Split a comma- or newline-separated list of emails. Empty segments are dropped.
     *
     * @return list<string>
     */
    public static function parseExcludeEmails(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $parts = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [];
        }
        $out = [];
        foreach ($parts as $part) {
            $normal = self::normalizeEmail($part);
            if ($normal !== '') {
                $out[] = $normal;
            }
        }

        return array_values(array_unique($out));
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * @param list<string> $excluded normalized emails
     */
    public static function isExcluded(string $memberEmail, array $excluded): bool
    {
        $normal = self::normalizeEmail($memberEmail);
        if ($normal === '') {
            return false;
        }

        return in_array($normal, $excluded, true);
    }

    /**
     * PasswordExpiry in the past means expiry date is on or before today (site local date).
     */
    public static function isExpiredDate(string $expiryYmd): bool
    {
        $expiryYmd = substr(trim($expiryYmd), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryYmd)) {
            return false;
        }

        return strtotime($expiryYmd) <= strtotime(date('Y-m-d'));
    }

    /**
     * @param array<int, string> $versions
     */
    public static function pickFrameworkVersion(array $versions): string
    {
        foreach ($versions as $version) {
            $normalized = ltrim((string) $version, 'vc');
            if (preg_match('/^\d+\.\d+/', $normalized)) {
                return $version;
            }
        }

        return 'unknown';
    }

    /**
     * Leading major from a framework version such as 5.3.24, v5.3.24, or c4.13.0.
     */
    public static function majorFromVersion(string $version): string
    {
        $normalized = ltrim($version, 'vVcC');
        if (preg_match('/^(\d+)/', $normalized, $matches)) {
            return $matches[1];
        }

        return 'unknown';
    }

    /**
     * Drop a remember-me row unless it belongs to an excluded member.
     * MemberID 0, or any id that is not excluded, is removed. That includes
     * rows whose member was deleted and is no longer in the Member table.
     *
     * @param list<int> $excludedMemberIds
     */
    public static function rememberHashShouldClear(int $memberId, array $excludedMemberIds): bool
    {
        if ($memberId <= 0) {
            return true;
        }

        return !in_array($memberId, $excludedMemberIds, true);
    }

    /**
     * How many remember-me rows a run should delete: every row that is not
     * kept for an excluded member.
     */
    public static function expectedRememberCleared(int $rememberBefore, int $rememberKeep): int
    {
        if ($rememberBefore < 0) {
            $rememberBefore = 0;
        }
        if ($rememberKeep < 0) {
            $rememberKeep = 0;
        }
        if ($rememberKeep > $rememberBefore) {
            return 0;
        }

        return $rememberBefore - $rememberKeep;
    }

    /**
     * Live-run checks. An empty list means the run matches exactly the rows
     * that should be gone. Tokens are counts only.
     *
     * Remember-me rows that should remain are the rows counted for excluded
     * members before deletion. Orphans and every other row should be gone.
     * A file session handler with zero sess_* files is not a failure; this
     * function does not take sessions_cleared.
     *
     * @return list<string>
     */
    public static function verificationFailures(
        int $membersFound,
        int $membersExcluded,
        int $membersExpired,
        int $membersFailed,
        int $membersStillActive,
        int $rememberBefore,
        int $rememberKeep,
        int $rememberCleared,
        int $rememberAfter,
        int $rememberKeptAfter,
        int $rememberLeftOnExpired,
        bool $sessionsSupported,
        bool $allowSessionsUntouched
    ): array {
        $failures = [];
        if ($membersFailed > 0) {
            $failures[] = 'members_failed:' . $membersFailed;
        }

        $target = $membersFound - $membersExcluded;
        if ($membersExpired !== $target) {
            $failures[] = 'members_expired_mismatch:' . $membersExpired;
        }
        if ($membersStillActive > 0) {
            $failures[] = 'members_still_active:' . $membersStillActive;
        }

        $expectedClear = self::expectedRememberCleared($rememberBefore, $rememberKeep);
        if ($rememberCleared !== $expectedClear) {
            $failures[] = 'remember_hashes_cleared:' . $rememberCleared;
        }
        if ($rememberAfter !== $rememberKeep) {
            $delta = $rememberAfter - $rememberKeep;
            if ($delta > 0) {
                $failures[] = 'remember_hashes_remaining:' . $delta;
            } else {
                $failures[] = 'remember_hashes_excluded_removed:' . (-$delta);
            }
        }
        if ($rememberKeptAfter !== $rememberKeep) {
            $failures[] = 'remember_hashes_excluded_kept:' . $rememberKeptAfter;
        }
        if ($rememberLeftOnExpired > 0) {
            $failures[] = 'remember_hashes_on_expired:' . $rememberLeftOnExpired;
        }
        if (!$sessionsSupported && !$allowSessionsUntouched) {
            $failures[] = 'sessions_unsupported:1';
        }

        return $failures;
    }

    /**
     * @param list<string> $failures
     */
    public static function formatVerificationFailures(array $failures): string
    {
        return implode(',', $failures);
    }
}