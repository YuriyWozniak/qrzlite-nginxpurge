<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Cache;

/**
 * Why a cache folder must not be emptied. The code names a language string
 * (PLG_SYSTEM_QRZLITENGINXPURGE_PROBLEM_<code>) with the path as %1$s and the detail as %2$s.
 */
final class Problem
{
    /** No folder is set. */
    public const NOT_SET = 'NOT_SET';

    /** The path is not absolute. */
    public const RELATIVE = 'RELATIVE';

    /** The folder does not exist, is not a folder, or is outside PHP's open_basedir. */
    public const MISSING = 'MISSING';

    /** The path has a symlink, ".", ".." or "//" in it; the detail is the real path. */
    public const NOT_REAL = 'NOT_REAL';

    /** The path is the file system root. */
    public const SYSTEM_ROOT = 'SYSTEM_ROOT';

    /** The path is the site root, a folder above it or a folder inside it; the detail is the site root. */
    public const SITE = 'SITE';

    /** PHP's user cannot delete files in the folder. */
    public const UNWRITABLE = 'UNWRITABLE';

    /** PHP's user cannot list the folder. */
    public const UNREADABLE = 'UNREADABLE';

    /** The folder holds something nginx does not make; the detail is its name. */
    public const FOREIGN = 'FOREIGN';

    private const MESSAGES = [
        self::NOT_SET     => 'no nginx cache folder is set',
        self::RELATIVE    => 'the nginx cache folder "%1$s" is not an absolute path',
        self::MISSING     => 'the nginx cache folder "%1$s" does not exist, is not a folder or is outside open_basedir',
        self::NOT_REAL    => 'the nginx cache folder "%1$s" is not its real path "%2$s" (a symlink, ".", ".." or "//")',
        self::SYSTEM_ROOT => 'the nginx cache folder "%1$s" is the file system root',
        self::SITE        => 'the nginx cache folder "%1$s" is the site root "%2$s", above it or inside it',
        self::UNWRITABLE  => 'the nginx cache folder "%1$s" is not writable by PHP',
        self::UNREADABLE  => 'the nginx cache folder "%1$s" cannot be read by PHP',
        self::FOREIGN     => 'the nginx cache folder "%1$s" holds "%2$s", which nginx does not make',
    ];

    public function __construct(
        public readonly string $code,
        public readonly string $path,
        public readonly string $detail = ''
    ) {
    }

    /**
     * The problem in English, for logs.
     */
    public function message(): string
    {
        return \sprintf(self::MESSAGES[$this->code] ?? $this->code, $this->path, $this->detail);
    }
}
