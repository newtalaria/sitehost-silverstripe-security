<?php

declare(strict_types=1);

/**
 * Session save-path parsing and handler classification without Silverstripe bootstrap.
 */
final class ExpireMemberSessionSupport
{
    public const PREFIX = 'sess_';

    /**
     * Parse session.save_path, including the N;MODE;/path form.
     */
    public static function parseSessionSavePath(string $iniPath): string
    {
        $path = trim($iniPath);
        if ($path === '') {
            return '';
        }
        if (str_contains($path, ';')) {
            $parts = explode(';', $path);
            $path = (string) end($parts);
        }

        return trim($path);
    }

    /**
     * @return 'files'|'redis'|'memcached'|'database'|'custom'|'unknown'
     */
    public static function classifyIniHandler(string $iniHandler): string
    {
        $iniHandler = strtolower(trim($iniHandler));
        return match ($iniHandler) {
            'files' => 'files',
            'redis' => 'redis',
            'memcached' => 'memcached',
            'user' => 'custom',
            default => $iniHandler === '' ? 'unknown' : 'custom',
        };
    }

  /**
   * @param class-string|null $handlerClass
   * @return 'files'|'redis'|'database'|'custom'
   */
    public static function classifySaveHandlerClass(?string $handlerClass): string
    {
        if ($handlerClass === null || $handlerClass === '') {
            return 'files';
        }
        $lower = strtolower($handlerClass);
        if (str_contains($lower, 'filesystem') || str_contains($lower, 'filesession')) {
            return 'files';
        }
        if (str_contains($lower, 'redis')) {
            return 'redis';
        }
        if (str_contains($lower, 'database') || str_contains($lower, 'mysql')) {
            return 'database';
        }

        return 'custom';
    }

    public static function fileHandlerSupported(string $iniHandler, ?string $handlerClass): bool
    {
        $ini = self::classifyIniHandler($iniHandler);
        if ($ini === 'redis' || $ini === 'memcached') {
            return false;
        }
        if ($handlerClass !== null && $handlerClass !== '') {
            return self::classifySaveHandlerClass($handlerClass) === 'files';
        }

        return $ini === 'files' || $ini === 'unknown';
    }

    /**
     * Count or delete sess_* session files under a directory tree.
     */
    public static function clearSessFilesInTree(string $baseDir, bool $dryRun): int
    {
        if ($baseDir === '' || !is_dir($baseDir)) {
            return 0;
        }
        $baseDir = realpath($baseDir);
        if ($baseDir === false) {
            return 0;
        }

        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getBasename();
            if (!str_starts_with($name, self::PREFIX)) {
                continue;
            }
            $count++;
            if (!$dryRun) {
                @unlink($file->getPathname());
            }
        }

        return $count;
    }
}