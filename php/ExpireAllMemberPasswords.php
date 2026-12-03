<?php

declare(strict_types=1);

/**
 * Force password change on next login for every Member (with optional email exclusions).
 * Bootstraps Silverstripe 4/5 through the application's vendor autoload and CoreKernel.
 * Prints only counts and version metadata — never emails, passwords, hashes, or tokens.
 */

require __DIR__ . '/ExpireMemberPasswordsSupport.php';
require __DIR__ . '/ExpireMemberSessionSupport.php';

use SilverStripe\Control\Director;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\CoreKernel;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Path;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\PasswordExpirationMiddleware;
use SilverStripe\Security\RememberLoginHash;

final class ExpireAllMemberPasswords
{
    private bool $dryRun;

    private bool $allowSessionsUntouched;

    /** @var list<string> */
    private array $excludeEmails;

    public function __construct(bool $dryRun, string $excludeRaw, bool $allowSessionsUntouched)
    {
        $this->dryRun = $dryRun;
        $this->allowSessionsUntouched = $allowSessionsUntouched;
        $this->excludeEmails = ExpireMemberPasswordsSupport::parseExcludeEmails($excludeRaw);
    }

    public function run(): void
    {
        /** @var array<string, int|string|bool> $report */
        $report = [
            'silverstripe_version' => 'unknown',
            'silverstripe_major' => 'unknown',
            'dry_run' => $this->dryRun,
            'members_found' => 0,
            'members_expired' => 0,
            'members_excluded' => 0,
            'members_failed' => 0,
            'remember_hashes_before' => 0,
            'remember_hashes_cleared' => 0,
            'sessions_cleared' => 0,
            'session_handler' => 'unknown',
            'session_invalidation_supported' => false,
            'password_expiration_middleware' => 'unknown',
            'verification_failures' => '',
            'verification_passed' => false,
        ];

        try {
            $this->prepareCliRequest();
            $this->assertSilverstripeProject();

            $kernel = new CoreKernel(getcwd() ?: '.');
            $kernel->boot();

            $report['silverstripe_version'] = $this->detectFrameworkVersion();
            $report['silverstripe_major'] = ExpireMemberPasswordsSupport::majorFromVersion(
                (string) $report['silverstripe_version']
            );
            $report['password_expiration_middleware'] = $this->detectPasswordExpirationMiddleware();

            $expiryDate = date('Y-m-d', strtotime('-1 day'));

            $members = Member::get();
            $report['members_found'] = (int) $members->count();

            /** @var list<int> $expiredMemberIds */
            $expiredMemberIds = [];
            /** @var list<int> $excludedMemberIds */
            $excludedMemberIds = [];

            $rememberBefore = (int) RememberLoginHash::get()->count();
            $report['remember_hashes_before'] = $rememberBefore;

            foreach ($members as $member) {
                if (!$member instanceof Member || !$member->exists()) {
                    continue;
                }
                $email = (string) $member->Email;
                if (ExpireMemberPasswordsSupport::isExcluded($email, $this->excludeEmails)) {
                    $report['members_excluded']++;
                    $excludedMemberIds[] = (int) $member->ID;
                    continue;
                }

                if ($this->dryRun) {
                    $report['members_expired']++;
                    $expiredMemberIds[] = (int) $member->ID;
                    continue;
                }

                try {
                    $member->PasswordExpiry = $expiryDate;
                    $member->AutoLoginHash = '';
                    $member->AutoLoginExpired = '2000-01-01 00:00:00';
                    if (method_exists($member, 'regenerateTempID')) {
                        $member->regenerateTempID();
                    }
                    $member->write();
                    $report['members_expired']++;
                    $expiredMemberIds[] = (int) $member->ID;
                } catch (Throwable $e) {
                    $report['members_failed']++;
                    fwrite(STDERR, "member_write_failed=1\n");
                }
            }

            $hashResult = $this->clearRememberHashes($excludedMemberIds, $rememberBefore);
            $report['remember_hashes_cleared'] = $hashResult['cleared'];

            DataObject::flush_and_destroy_cache();

            $sessionResult = $this->invalidateSessions();
            $report['session_handler'] = $sessionResult['handler'];
            $report['session_invalidation_supported'] = $sessionResult['supported'];
            $report['sessions_cleared'] = $sessionResult['cleared'];

            $failures = $this->verify(
                (int) $report['members_found'],
                (int) $report['members_excluded'],
                (int) $report['members_expired'],
                (int) $report['members_failed'],
                $expiredMemberIds,
                $excludedMemberIds,
                (int) $report['remember_hashes_before'],
                $hashResult['keep'],
                $hashResult['cleared'],
                $sessionResult
            );
            $report['verification_failures'] = ExpireMemberPasswordsSupport::formatVerificationFailures($failures);
            $report['verification_passed'] = $failures === [];
        } catch (Throwable $e) {
            fwrite(STDERR, 'task_error=1' . "\n");
            $report['verification_failures'] = 'task_error:1';
            $report['verification_passed'] = false;
        } finally {
            $this->printReport($report);
        }

        if (!$report['verification_passed'] && !$this->dryRun) {
            exit(1);
        }
    }

    /**
     * Remove every RememberLoginHash that is not kept for an excluded member.
     * Rows whose MemberID is missing, 0, or not an excluded member are cleared.
     * A second run with nothing left to delete returns zero and still passes.
     *
     * @param list<int> $excludedMemberIds
     * @return array{cleared: int, keep: int}
     */
    private function clearRememberHashes(array $excludedMemberIds, int $rememberBefore): array
    {
        if ($rememberBefore === 0) {
            return ['cleared' => 0, 'keep' => 0];
        }

        /** @var list<object> $toDelete */
        $toDelete = [];
        $keep = 0;
        foreach (RememberLoginHash::get() as $hash) {
            $memberId = (int) $hash->MemberID;
            if (!ExpireMemberPasswordsSupport::rememberHashShouldClear($memberId, $excludedMemberIds)) {
                $keep++;
                continue;
            }
            $toDelete[] = $hash;
        }

        if (!$this->dryRun) {
            foreach ($toDelete as $hash) {
                $hash->delete();
            }
        }

        return ['cleared' => count($toDelete), 'keep' => $keep];
    }

    /**
     * @return array{handler: string, supported: bool, cleared: int}
     */
    private function invalidateSessions(): array
    {
        $iniHandler = (string) ini_get('session.save_handler');
        $handlerClass = null;
        try {
            $saveHandler = Session::getSaveHandler();
            if ($saveHandler !== null) {
                $handlerClass = $saveHandler::class;
            }
        } catch (Throwable $e) {
            $handlerClass = null;
        }

        $supported = ExpireMemberSessionSupport::fileHandlerSupported($iniHandler, $handlerClass);
        $handler = $handlerClass !== null
            ? ExpireMemberSessionSupport::classifySaveHandlerClass($handlerClass)
            : ExpireMemberSessionSupport::classifyIniHandler($iniHandler);

        if (!$supported) {
            if (!$this->dryRun && !$this->allowSessionsUntouched) {
                fwrite(STDERR, "session_handler_unsupported=1\n");
            }
            if ($this->dryRun) {
                return ['handler' => $handler, 'supported' => false, 'cleared' => 0];
            }

            return ['handler' => $handler, 'supported' => false, 'cleared' => 0];
        }

        $savePath = $this->resolveSessionSavePath();
        $cleared = ExpireMemberSessionSupport::clearSessFilesInTree($savePath, $this->dryRun);

        return ['handler' => 'files', 'supported' => true, 'cleared' => $cleared];
    }

    private function resolveSessionSavePath(): string
    {
        $path = ExpireMemberSessionSupport::parseSessionSavePath((string) ini_get('session.save_path'));

        if (class_exists(Session::class)) {
            $ssPath = Session::config()->get('session_store_path');
            if (is_string($ssPath) && $ssPath !== '') {
                $path = $ssPath;
            }
        }

        $envPath = getenv('SS_SESSION_SAVE_PATH') ?: getenv('PHP_SESSION_SAVE_PATH');
        if (is_string($envPath) && $envPath !== '') {
            $path = ExpireMemberSessionSupport::parseSessionSavePath($envPath);
        }

        if ($path === '') {
            $path = sys_get_temp_dir();
        }

        $root = getcwd() ?: '.';
        if ($path[0] !== '/' && $path[0] !== '\\') {
            $path = Path::join($root, $path);
        }

        return $path;
    }

    /**
     * Vendor _config.php files read $_SERVER during CLI boot. Silverstripe's
     * kernel does not set a request, so an unset REQUEST_URI becomes a warning
     * on stdout and lands in the counts report.
     */
    private function prepareCliRequest(): void
    {
        $_SERVER['REQUEST_URI'] ??= '/';
        if (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '') {
            return;
        }
        $siteUrl = getenv('SITEHOST_SITE_URL');
        if (!is_string($siteUrl) || $siteUrl === '') {
            return;
        }
        $host = parse_url($siteUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            $host = parse_url('https://' . ltrim($siteUrl, '/'), PHP_URL_HOST);
        }
        if (is_string($host) && $host !== '') {
            $_SERVER['HTTP_HOST'] = $host;
        }
    }

    private function detectPasswordExpirationMiddleware(): string
    {
        if (!class_exists(PasswordExpirationMiddleware::class)) {
            return 'unavailable';
        }
        try {
            $lists = [];
            $fromDirector = $this->middlewaresFromDirectorInstance();
            if ($fromDirector !== null) {
                $lists[] = $fromDirector;
            }
            $fromSpec = $this->middlewaresFromInjectorSpec();
            if ($fromSpec !== null) {
                $lists[] = $fromSpec;
            }
            if ($lists === []) {
                return 'unknown';
            }
            foreach ($lists as $middlewares) {
                if ($this->middlewareListEnablesPasswordExpiration($middlewares)) {
                    return 'enabled';
                }
            }
        } catch (Throwable $e) {
            return 'unknown';
        }

        return 'disabled';
    }

    /**
     * @return array<mixed>|null
     */
    private function middlewaresFromDirectorInstance(): ?array
    {
        if (!class_exists(Injector::class)) {
            return null;
        }
        try {
            $director = Injector::inst()->get(Director::class);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_object($director) || !method_exists($director, 'getMiddlewares')) {
            return null;
        }
        $middlewares = $director->getMiddlewares();

        return is_array($middlewares) ? $middlewares : null;
    }

    /**
     * Injector properties are not on Director::config(). The site YAML that
     * enables PasswordExpirationMiddleware lives on the Director service spec.
     *
     * @return array<mixed>|null
     */
    private function middlewaresFromInjectorSpec(): ?array
    {
        $candidates = [];
        if (class_exists(Injector::class)) {
            try {
                $injector = Injector::inst();
                if (method_exists($injector, 'getServiceSpec')) {
                    $candidates[] = $injector->getServiceSpec(Director::class);
                }
            } catch (Throwable $e) {
                // Spec lookup is the fallback when the Director instance has no list.
            }
        }
        if (class_exists(Config::class) && class_exists(Injector::class)) {
            try {
                $candidates[] = Config::inst()->get(Injector::class, Director::class);
            } catch (Throwable $e) {
                // Config is the same YAML when the service spec is not registered yet.
            }
        }

        $empty = null;
        foreach ($candidates as $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $properties = $spec['properties'] ?? null;
            if (!is_array($properties)) {
                continue;
            }
            $middlewares = $properties['Middlewares'] ?? null;
            if (!is_array($middlewares)) {
                continue;
            }
            if ($middlewares !== []) {
                return $middlewares;
            }
            $empty ??= $middlewares;
        }

        return $empty;
    }

    /**
     * @param array<mixed> $middlewares
     */
    private function middlewareListEnablesPasswordExpiration(array $middlewares): bool
    {
        foreach ($middlewares as $key => $middleware) {
            if (stripos((string) $key, 'PasswordExpiration') !== false) {
                return true;
            }
            if (is_object($middleware) && $middleware instanceof PasswordExpirationMiddleware) {
                return true;
            }
            if (is_string($middleware) && stripos($middleware, 'PasswordExpiration') !== false) {
                return true;
            }
        }

        return false;
    }

    private function assertSilverstripeProject(): void
    {
        $root = getcwd();
        if ($root === false || !is_file($root . '/vendor/autoload.php')) {
            throw new RuntimeException('No vendor/autoload.php');
        }
        if (!is_file($root . '/vendor/bin/sake') && !is_dir($root . '/vendor/silverstripe/framework')) {
            throw new RuntimeException('No Silverstripe framework');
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
                // Optional metadata.
            }
        }

        return ExpireMemberPasswordsSupport::pickFrameworkVersion($candidates);
    }

    /**
     * @param list<int> $expiredMemberIds
     * @param list<int> $excludedMemberIds
     * @param array{handler: string, supported: bool, cleared: int} $sessionResult
     * @return list<string>
     */
    private function verify(
        int $membersFound,
        int $membersExcluded,
        int $membersExpired,
        int $membersFailed,
        array $expiredMemberIds,
        array $excludedMemberIds,
        int $rememberBefore,
        int $rememberKeep,
        int $rememberCleared,
        array $sessionResult
    ): array {
        if ($this->dryRun) {
            return [];
        }

        $membersStillActive = 0;
        foreach (Member::get() as $member) {
            if (!$member instanceof Member || !$member->exists()) {
                continue;
            }
            if (ExpireMemberPasswordsSupport::isExcluded((string) $member->Email, $this->excludeEmails)) {
                continue;
            }
            if (!$member->isPasswordExpired()) {
                $membersStillActive++;
            }
        }

        $rememberAfter = (int) RememberLoginHash::get()->count();
        $leftOnExpired = $expiredMemberIds === []
            ? 0
            : (int) RememberLoginHash::get()->filter('MemberID', $expiredMemberIds)->count();
        $keptAfter = $excludedMemberIds === []
            ? 0
            : (int) RememberLoginHash::get()->filter('MemberID', $excludedMemberIds)->count();

        return ExpireMemberPasswordsSupport::verificationFailures(
            $membersFound,
            $membersExcluded,
            $membersExpired,
            $membersFailed,
            $membersStillActive,
            $rememberBefore,
            $rememberKeep,
            $rememberCleared,
            $rememberAfter,
            $keptAfter,
            $leftOnExpired,
            (bool) $sessionResult['supported'],
            $this->allowSessionsUntouched
        );
    }

    /**
     * @param array<string, int|string|bool> $report
     */
    private function printReport(array $report): void
    {
        foreach ($report as $key => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $this->printLine($key . '=' . $value);
        }
    }

    private function printLine(string $line): void
    {
        echo $line, "\n";
    }
}

$dryRun = in_array(strtolower(getenv('PASSWORD_EXPIRE_DRY_RUN') ?: 'true'), ['1', 'true', 'yes'], true);
$exclude = getenv('PASSWORD_EXPIRE_EXCLUDE_EMAILS') ?: '';
$allowSessionsUntouched = in_array(
    strtolower(getenv('PASSWORD_EXPIRE_ALLOW_SESSIONS_UNTOUCHED') ?: 'false'),
    ['1', 'true', 'yes'],
    true
);

(new ExpireAllMemberPasswords($dryRun, $exclude, $allowSessionsUntouched))->run();