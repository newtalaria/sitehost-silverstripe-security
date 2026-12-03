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
}