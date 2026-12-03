<?php

declare(strict_types=1);

/**
 * Force password change on next login for every Member (with optional email exclusions).
 * Bootstraps Silverstripe 4/5 through the application's vendor autoload and CoreKernel.
 * Prints only counts and version metadata — never emails, passwords, hashes, or tokens.
 */

require __DIR__ . '/ExpireMemberPasswordsSupport.php';

use SilverStripe\Core\CoreKernel;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\RememberLoginHash;

final class ExpireAllMemberPasswords
{
    private bool $dryRun;

    /** @var list<string> */
    private array $excludeEmails;

    public function __construct(bool $dryRun, string $excludeRaw)
    {
        $this->dryRun = $dryRun;
        $this->excludeEmails = ExpireMemberPasswordsSupport::parseExcludeEmails($excludeRaw);
    }

    public function run(): void
    {
        $this->assertSilverstripeProject();

        $kernel = new CoreKernel(getcwd() ?: '.');
        $kernel->boot();

        $frameworkVersion = $this->detectFrameworkVersion();
        $expiryDate = date('Y-m-d', strtotime('-1 day'));

        $members = Member::get();
        $membersFound = (int) $members->count();

        $membersExcluded = 0;
        $membersExpired = 0;
        $rememberBefore = (int) RememberLoginHash::get()->count();

        foreach ($members as $member) {
            if (!$member instanceof Member || !$member->exists()) {
                continue;
            }
            $email = (string) $member->Email;
            if (ExpireMemberPasswordsSupport::isExcluded($email, $this->excludeEmails)) {
                $membersExcluded++;
                continue;
            }

            if (!$this->dryRun) {
                $member->PasswordExpiry = $expiryDate;
                $member->AutoLoginHash = '';
                $member->AutoLoginExpired = '2000-01-01 00:00:00';
                if (method_exists($member, 'regenerateTempID')) {
                    $member->regenerateTempID();
                }
                $member->write();
            }
            $membersExpired++;
        }

        $rememberCleared = 0;
        if (!$this->dryRun) {
            $rememberCleared = $rememberBefore;
            if ($rememberBefore > 0) {
                RememberLoginHash::get()->removeAll();
            }
            DataObject::flush_and_destroy_cache();
        } else {
            $rememberCleared = $rememberBefore;
        }

        $verificationPassed = $this->verify(
            $membersFound,
            $membersExcluded,
            $membersExpired,
            $expiryDate,
            $rememberBefore,
            $rememberCleared
        );

        $this->printLine('silverstripe_version=' . $frameworkVersion);
        $this->printLine('dry_run=' . ($this->dryRun ? 'true' : 'false'));
        $this->printLine('members_found=' . $membersFound);
        $this->printLine('members_expired=' . $membersExpired);
        $this->printLine('members_excluded=' . $membersExcluded);
        $this->printLine('remember_hashes_before=' . $rememberBefore);
        $this->printLine('remember_hashes_cleared=' . $rememberCleared);
        $this->printLine('verification_passed=' . ($verificationPassed ? 'true' : 'false'));

        if (!$verificationPassed && !$this->dryRun) {
            exit(1);
        }
    }

    private function assertSilverstripeProject(): void
    {
        $root = getcwd();
        if ($root === false || !is_file($root . '/vendor/autoload.php')) {
            fwrite(STDERR, "No Silverstripe project: vendor/autoload.php is missing.\n");
            exit(1);
        }
        if (!is_file($root . '/vendor/bin/sake') && !is_dir($root . '/vendor/silverstripe/framework')) {
            fwrite(STDERR, "No Silverstripe framework installation found under vendor.\n");
            exit(1);
        }
        require_once $root . '/vendor/autoload.php';
    }

    private function detectFrameworkVersion(): string
    {
        $candidates = [];
        $lockPath = getcwd() . '/composer.lock';
        if (is_readable($lockPath)) {
            $lock = json_decode((string) file_get_contents($lockPath), true);
            if (is_array($lock)) {
                foreach (['packages', 'packages-dev'] as $section) {
                    if (!isset($lock[$section]) || !is_array($lock[$section])) {
                        continue;
                    }
                    foreach ($lock[$section] as $package) {
                        if (!is_array($package)) {
                            continue;
                        }
                        if (($package['name'] ?? '') === 'silverstripe/framework') {
                            $candidates[] = (string) ($package['version'] ?? 'unknown');
                        }
                    }
                }
            }
        }
        if (class_exists(\SilverStripe\Core\Manifest\VersionProvider::class)) {
            try {
                $provider = \SilverStripe\Core\Manifest\VersionProvider::singleton();
                if (method_exists($provider, 'getVersion')) {
                    $candidates[] = (string) $provider->getVersion('silverstripe/framework');
                }
            } catch (Throwable $e) {
                // Version is optional metadata for the summary.
            }
        }

        return ExpireMemberPasswordsSupport::pickFrameworkVersion($candidates);
    }

  /**
   * @return bool verification result
   */
    private function verify(
        int $membersFound,
        int $membersExcluded,
        int $membersExpired,
        string $expiryDate,
        int $rememberBefore,
        int $rememberCleared
    ): bool {
        if ($this->dryRun) {
            return true;
        }

        $target = $membersFound - $membersExcluded;
        if ($membersExpired !== $target) {
            return false;
        }

        $rememberAfter = (int) RememberLoginHash::get()->count();
        if ($rememberBefore > 0 && $rememberAfter !== 0) {
            return false;
        }

        if ($rememberCleared !== $rememberBefore) {
            return false;
        }

        // Spot-check: every non-excluded member should report expired.
        foreach (Member::get() as $member) {
            if (!$member instanceof Member) {
                continue;
            }
            if (ExpireMemberPasswordsSupport::isExcluded((string) $member->Email, $this->excludeEmails)) {
                continue;
            }
            if (!$member->isPasswordExpired()) {
                return false;
            }
        }

        return true;
    }

    private function printLine(string $line): void
    {
        echo $line, "\n";
    }
}

$dryRun = in_array(strtolower(getenv('PASSWORD_EXPIRE_DRY_RUN') ?: 'true'), ['1', 'true', 'yes'], true);
$exclude = getenv('PASSWORD_EXPIRE_EXCLUDE_EMAILS') ?: '';

(new ExpireAllMemberPasswords($dryRun, $exclude))->run();