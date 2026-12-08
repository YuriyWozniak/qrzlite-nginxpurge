<?php

namespace QrzLite\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Cache\CacheFolder;
use QrzLite\Plugin\System\NginxPurge\Cache\Problem;
use QrzLite\Plugin\System\NginxPurge\Cache\ProblemException;
use QrzLite\Tests\Support\TempFolders;

/**
 * The safety rules: a wrong path never deletes anything, and a right one deletes only nginx's files.
 */
final class CacheFolderTest extends TestCase
{
    use TempFolders;

    /** A site root that is not near the test folders. */
    private const NO_SITE = '/qrzlite-nginxpurge-no-site';

    /**
     * A cache file name: the MD5 of a cache key.
     */
    private static function key(int $n): string
    {
        return md5('https' . 'GET' . 'example.com/page' . $n);
    }

    /**
     * A cache folder with levels=1:2, as nginx fills it: cache files, a temporary file, and a temporary file
     * copied between file systems.
     */
    private function cache(): string
    {
        return $this->makeFiles($this->tempFolder() . '/cache', [
            'b/49/' . self::key(1),
            'c/62/' . self::key(2),
            'c/62/' . self::key(3) . '.0000000042',
            'a/a3/0000000043',
        ]);
    }

    /**
     * A folder that looks like a Joomla site.
     */
    private function site(): string
    {
        return $this->makeFiles($this->tempFolder() . '/site', [
            'index.php',
            'configuration.php',
            'images/' . self::key(1),
            'cache/page/' . self::key(2),
            'administrator/index.php',
        ]);
    }

    private function problem(string $path, string $site = ''): ?Problem
    {
        return (new CacheFolder($path, $site !== '' ? $site : self::NO_SITE))->check();
    }

    public function testEmptiesACacheFolder(): void
    {
        $cache  = $this->cache();
        $folder = new CacheFolder($cache, $this->site());

        $this->assertNull($folder->check());
        $this->assertSame(4, $folder->purge());
        $this->assertSame([], $this->filesIn($cache));
        $this->assertDirectoryExists($cache . '/c/62', 'Folders are kept');
        $this->assertSame(0, $folder->purge(), 'An empty cache is fine');
    }

    public function testAcceptsAnEmptyFolderAndATrailingSlash(): void
    {
        $empty = $this->tempFolder() . '/empty';
        mkdir($empty);

        $this->assertNull($this->problem($empty));
        $this->assertNull($this->problem($empty . '/'));
        $this->assertNull($this->problem('  ' . $empty . "\t"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wrongPaths(): array
    {
        return [
            'empty'        => ['', Problem::NOT_SET],
            'spaces'       => ['   ', Problem::NOT_SET],
            'relative'     => ['cache', Problem::RELATIVE],
            'relative dot' => ['./cache', Problem::RELATIVE],
            'missing'      => ['{temp}/missing', Problem::MISSING],
            'a file'       => ['{temp}/cache/b/49/' . self::key(1), Problem::MISSING],
            'with ..'      => ['{temp}/cache/b/..', Problem::NOT_REAL],
            'with .'       => ['{temp}/./cache', Problem::NOT_REAL],
            'with //'      => ['{temp}//cache', Problem::NOT_REAL],
            'temp folder'  => ['{temp}', Problem::FOREIGN],
        ];
    }

    #[DataProvider('wrongPaths')]
    public function testRefusesAWrongPath(string $path, string $code): void
    {
        $cache  = $this->cache();
        $before = $this->filesIn($cache);
        $path   = str_replace('{temp}', $this->tempFolder(), $path);
        $folder = new CacheFolder($path, self::NO_SITE);

        $this->assertSame($code, $folder->check()?->code);

        try {
            $folder->purge();
            $this->fail('purge() must refuse');
        } catch (ProblemException $e) {
            $this->assertSame($code, $e->problem->code);
        }

        $this->assertSame($before, $this->filesIn($cache), 'Nothing is deleted');
    }

    public function testTellsTheRealPath(): void
    {
        $this->cache();
        $problem = $this->problem($this->tempFolder() . '/cache/b/../');

        $this->assertSame(Problem::NOT_REAL, $problem?->code);
        $this->assertSame($this->tempFolder() . '/cache', $problem->detail);
    }

    public function testRefusesTheFileSystemRoot(): void
    {
        $root = str_replace('\\', '/', (string) realpath('/'));

        $this->assertSame(Problem::SYSTEM_ROOT, $this->problem($root)?->code);
    }

    public function testRefusesTheSiteRootAndFoldersAboveAndInsideIt(): void
    {
        $site   = $this->site();
        $before = $this->filesIn($site);

        foreach ([$site, $this->tempFolder(), $site . '/images', $site . '/cache/page'] as $path) {
            $folder  = new CacheFolder($path, $site);
            $problem = $folder->check();
            $this->assertSame(Problem::SITE, $problem?->code, $path);
            $this->assertSame($site, $problem->detail);

            try {
                $folder->purge();
                $this->fail('purge() must refuse ' . $path);
            } catch (ProblemException) {
            }
        }

        $this->assertSame($before, $this->filesIn($site));
    }

    public function testASiteRootWithASimilarNameIsNotTheSite(): void
    {
        $this->makeFiles($this->tempFolder(), ['site/index.php']);
        mkdir($this->tempFolder() . '/site-cache');

        $this->assertNull($this->problem($this->tempFolder() . '/site-cache', $this->tempFolder() . '/site'));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function foreignTopLevels(): array
    {
        return [
            'a file'                  => [['index.php'], 'index.php'],
            'a cache file at the top' => [[self::key(1)], self::key(1)],
            'a folder'                => [['images/x.jpg'], 'images'],
            'a 3-character folder'    => [['abc/' . self::key(1)], 'abc'],
            'an upper-case folder'    => [['AB/' . self::key(1)], 'AB'],
            'a hidden file'           => [['.htaccess'], '.htaccess'],
            'git objects'             => [['1f/' . substr(self::key(1), 0, 38) . 'aaaaaa', 'info/packs', 'pack/p.pack'], 'info'],
        ];
    }

    /**
     * @param  list<string>  $extra
     */
    #[DataProvider('foreignTopLevels')]
    public function testRefusesAFolderWithSomethingElseAtTheTop(array $extra, string $name): void
    {
        $cache  = $this->makeFiles($this->cache(), $extra);
        $before = $this->filesIn($cache);

        $problem = $this->problem($cache);
        $this->assertSame(Problem::FOREIGN, $problem?->code);
        $this->assertSame($name, $problem->detail);

        $this->expectException(ProblemException::class);

        try {
            (new CacheFolder($cache, self::NO_SITE))->purge();
        } finally {
            $this->assertSame($before, $this->filesIn($cache));
        }
    }

    public function testLeavesWhatNginxDoesNotMakeInsideTheLevels(): void
    {
        $cache = $this->makeFiles($this->cache(), [
            'b/notes.txt',
            'b/49/notes.txt',
            'b/49/' . strtoupper(self::key(2)),
            'b/49/' . self::key(2) . 'a',
            'b/49/' . substr(self::key(2), 1),
            'b/49/' . self::key(2) . '.42',
            'b/49/' . self::key(2) . '.tmp',
            'b/49/000000004',
            'b/sub/' . self::key(2),
            'b/ABC/' . self::key(2),
            'b/49/x/' . self::key(2),
            'b/49/1/2/' . self::key(2),
        ]);

        $this->assertSame(4, (new CacheFolder($cache, self::NO_SITE))->purge());
        $this->assertEqualsCanonicalizing([
            'b/49/' . self::key(2) . '.42',
            'b/49/' . self::key(2) . '.tmp',
            'b/49/' . self::key(2) . 'a',
            'b/49/' . '000000004',
            'b/49/' . strtoupper(self::key(2)),
            'b/49/' . substr(self::key(2), 1),
            'b/49/1/2/' . self::key(2),
            'b/49/notes.txt',
            'b/49/x/' . self::key(2),
            'b/ABC/' . self::key(2),
            'b/notes.txt',
            'b/sub/' . self::key(2),
        ], $this->filesIn($cache));
    }

    public function testThreeLevelsAreEmptied(): void
    {
        $cache = $this->makeFiles($this->tempFolder() . '/cache', ['b/49/84/' . self::key(1)]);

        $this->assertSame(1, (new CacheFolder($cache, self::NO_SITE))->purge());
        $this->assertSame([], $this->filesIn($cache));
    }

    public function testRefusesASymlinkedPath(): void
    {
        $cache = $this->cache();
        $link  = $this->tempFolder() . '/link';
        $this->symlinkOrSkip($cache, $link);

        $problem = $this->problem($link);
        $this->assertSame(Problem::NOT_REAL, $problem?->code);
        $this->assertSame($cache, $problem->detail);
        $this->assertCount(4, $this->filesIn($cache));
    }

    public function testRefusesAPathThroughASymlinkedParent(): void
    {
        $cache = $this->cache();
        $link  = $this->tempFolder() . '/parent';
        $this->symlinkOrSkip($this->tempFolder(), $link);

        $this->assertSame(Problem::NOT_REAL, $this->problem($link . '/cache')?->code);
        $this->assertCount(4, $this->filesIn($cache));
    }

    public function testRefusesASymlinkAtTheTop(): void
    {
        $cache   = $this->cache();
        $outside = $this->makeFiles($this->tempFolder() . '/outside', ['49/' . self::key(1)]);
        $this->symlinkOrSkip($outside, $cache . '/d');

        $problem = $this->problem($cache);
        $this->assertSame(Problem::FOREIGN, $problem?->code);
        $this->assertSame('d', $problem->detail);
        $this->assertCount(1, $this->filesIn($outside));
    }

    public function testNeverFollowsOrRemovesASymlinkInside(): void
    {
        $cache   = $this->cache();
        $outside = $this->makeFiles($this->tempFolder() . '/outside', [self::key(1), '49/' . self::key(2)]);
        $this->symlinkOrSkip($outside, $cache . '/b/aa');
        $this->symlinkOrSkip($outside . '/' . self::key(1), $cache . '/b/49/' . self::key(3));

        $this->assertSame(4, (new CacheFolder($cache, self::NO_SITE))->purge());
        $this->assertSame([self::key(1), '49/' . self::key(2)], $this->filesIn($outside), 'Nothing outside is deleted');
        $this->assertTrue(is_link($cache . '/b/aa'), 'The folder link stays');
        $this->assertTrue(is_link($cache . '/b/49/' . self::key(3)), 'The file link stays');
    }

    public function testRefusesAFolderPhpCannotWrite(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (\function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Folder permissions are not checked on Windows or as root');
        }

        $cache = $this->cache();
        chmod($cache, 0555);

        $this->assertSame(Problem::UNWRITABLE, $this->problem($cache)?->code);
        chmod($cache, 0755);
    }

    public function testKeepsThePathAsSet(): void
    {
        $this->assertSame('/var/cache/nginx/example', (new CacheFolder(" /var/cache/nginx/example/ \n", self::NO_SITE))->path());
        $this->assertSame('/', (new CacheFolder('///', self::NO_SITE))->path());
        $this->assertNotNull($this->problem('///'));
    }

    public function testRefusesAFolderPhpCannotList(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (\function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Folder permissions are not checked on Windows or as root');
        }

        $cache = $this->cache();
        chmod($cache, 0333);

        try {
            $this->assertSame(Problem::UNREADABLE, $this->problem($cache)?->code);
        } finally {
            chmod($cache, 0755);
        }
    }

    public function testCountsWhatItCannotDelete(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (\function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Folder permissions are not checked on Windows or as root');
        }

        $cache  = $this->makeFiles($this->cache(), ['d/00/' . self::key(1)]);
        $folder = new CacheFolder($cache, self::NO_SITE);
        chmod($cache . '/c/62', 0555);
        chmod($cache . '/d', 0);

        try {
            $this->assertSame(2, $folder->purge());
            $this->assertSame(3, $folder->failed(), 'Two files in c/62 and the folder d');
        } finally {
            chmod($cache . '/c/62', 0755);
            chmod($cache . '/d', 0755);
        }

        $this->assertCount(3, $this->filesIn($cache));
    }

    public function testEveryProblemHasAMessage(): void
    {
        $codes = (new \ReflectionClass(Problem::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC);

        foreach ($codes as $code) {
            $message = (new Problem((string) $code, '/x', '/y'))->message();
            $this->assertStringNotContainsString((string) $code, $message);

            if ($code !== Problem::NOT_SET) {
                $this->assertStringContainsString('/x', $message);
            }
        }
    }
}
