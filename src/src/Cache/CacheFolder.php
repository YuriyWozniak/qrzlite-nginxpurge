<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Cache;

/**
 * An nginx cache folder (fastcgi_cache_path, proxy_cache_path) that can be emptied safely.
 *
 * A wrong path must never delete anything else, so the folder is checked before every purge:
 * - the path must be absolute and be the folder's real path: no symlink anywhere in it, no "." or "..";
 * - it must not be the file system root, the site root, a folder above the site root or a folder inside it;
 * - it must be writable;
 * - its top level must hold only nginx's level folders (1 or 2 lowercase hex characters, "levels=1:2"):
 *   a single other entry means the path points somewhere else, and nothing is deleted.
 *
 * The purge then deletes only files that nginx names: the 32 hex characters of the cache key's MD5, and its
 * temporary files (10 digits, or the key and 10 digits). It never follows or removes a symlink, never enters a
 * folder whose name is not a level name, goes no deeper than nginx's 3 levels and removes no folders. A targeted
 * purge (purgePages) keeps all of that, and deletes only the cache files whose key matches a page set.
 */
final class CacheFolder
{
    /** Names of nginx's level folders. */
    private const LEVEL = '/^[0-9a-f]{1,2}$/D';

    /** Names of nginx's cache files and temporary files. */
    private const FILE = '/^(?:[0-9a-f]{32}(?:\.[0-9]{10})?|[0-9]{10})$/D';

    /** Names of nginx's cache files, without its temporary files. */
    private const PAGE = '/^[0-9a-f]{32}$/D';

    /** How much of a cache file is read to find its key. */
    private const KEY_READ = 65536;

    /** nginx allows at most 3 levels. */
    private const MAX_LEVELS = 3;

    private string $path;

    private string $siteRoot;

    /** Files and folders of the last purge that PHP could not delete or read. */
    private int $failed = 0;

    /**
     * @param  string  $path      The cache folder, as set in the plugin
     * @param  string  $siteRoot  The Joomla site root (JPATH_ROOT)
     */
    public function __construct(string $path, string $siteRoot)
    {
        $this->path     = self::normalise(trim($path));
        $this->siteRoot = $siteRoot;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Why the folder must not be emptied, or null when it can be.
     */
    public function check(): ?Problem
    {
        $path = $this->path;

        if ($path === '') {
            return new Problem(Problem::NOT_SET, $path);
        }

        if (!preg_match('#^(?:/|[A-Za-z]:/)#', $path)) {
            return new Problem(Problem::RELATIVE, $path);
        }

        $real = @realpath($path);

        if ($real === false || !@is_dir($real)) {
            return new Problem(Problem::MISSING, $path);
        }

        $real = self::normalise($real);

        if (@is_link($path) || $real !== $path) {
            return new Problem(Problem::NOT_REAL, $path, $real);
        }

        if (preg_match('#^(?:/|[A-Za-z]:/)$#', $real)) {
            return new Problem(Problem::SYSTEM_ROOT, $path);
        }

        $site = $this->siteRoot === '' ? '' : self::normalise((string) (@realpath($this->siteRoot) ?: $this->siteRoot));

        if ($site !== '' && ($real === $site || str_starts_with($site . '/', $real . '/') || str_starts_with($real . '/', $site . '/'))) {
            return new Problem(Problem::SITE, $path, $site);
        }

        if (!is_writable($real)) {
            return new Problem(Problem::UNWRITABLE, $path);
        }

        $names = @scandir($real);

        if ($names === false) {
            return new Problem(Problem::UNREADABLE, $path);
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $item = $real . '/' . $name;

            if (!preg_match(self::LEVEL, $name) || is_link($item) || !is_dir($item)) {
                return new Problem(Problem::FOREIGN, $path, $name);
            }
        }

        return null;
    }

    /**
     * Deletes the cached pages.
     *
     * @return  int  The number of files deleted
     *
     * @throws  ProblemException  When the folder must not be emptied (see check())
     */
    public function purge(): int
    {
        $problem = $this->check();

        if ($problem !== null) {
            throw new ProblemException($problem);
        }

        $this->failed = 0;

        return $this->clear($this->path, 0);
    }

    /**
     * Deletes the cached pages of a page set only: reads the key that nginx stores in each cache file, and deletes
     * the file when the page set matches it (or when the file has no readable key). nginx's temporary files are
     * left alone. The same checks and limits as purge().
     *
     * @return  int  The number of files deleted
     *
     * @throws  ProblemException  When the folder must not be emptied (see check())
     */
    public function purgePages(PageSet $pages): int
    {
        $problem = $this->check();

        if ($problem !== null) {
            throw new ProblemException($problem);
        }

        $this->failed = 0;

        return $this->clear($this->path, 0, $pages);
    }

    /**
     * How many of nginx's files and level folders the last purge could not delete or read (permissions).
     */
    public function failed(): int
    {
        return $this->failed;
    }

    /**
     * The cache key that nginx writes after the binary header of a cache file ("\nKEY: ...\n"), or null.
     */
    public static function key(string $file): ?string
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            return null;
        }

        $head = '';

        while (\strlen($head) < self::KEY_READ && !feof($handle)) {
            $chunk = fread($handle, 4096);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $head .= $chunk;
            $start = strpos($head, "\nKEY: ");

            if ($start !== false && ($end = strpos($head, "\n", $start + 6)) !== false) {
                fclose($handle);

                return substr($head, $start + 6, $end - $start - 6);
            }
        }

        fclose($handle);

        return null;
    }

    private function clear(string $folder, int $level, ?PageSet $pages = null): int
    {
        $handle = @opendir($folder);

        if ($handle === false) {
            $this->failed++;

            return 0;
        }

        $deleted = 0;

        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $item = $folder . '/' . $name;

            if (is_link($item)) {
                continue;
            }

            if (is_dir($item)) {
                if ($level < self::MAX_LEVELS && preg_match(self::LEVEL, $name)) {
                    $deleted += $this->clear($item, $level + 1, $pages);
                }

                continue;
            }

            if ($pages !== null && (!preg_match(self::PAGE, $name) || ($level > 0 && is_file($item) && !$pages->matches(self::key($item))))) {
                continue;
            }

            if ($level > 0 && preg_match(self::FILE, $name) && is_file($item)) {
                if (@unlink($item)) {
                    $deleted++;
                } else {
                    $this->failed++;
                }
            }
        }

        closedir($handle);

        return $deleted;
    }

    /**
     * Forward slashes, no slash at the end (except for a root).
     */
    private static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        if (\strlen($path) > 1 && !preg_match('#^[A-Za-z]:/$#', $path)) {
            $path = rtrim($path, '/');

            if ($path === '') {
                $path = '/';
            }
        }

        return $path;
    }
}
