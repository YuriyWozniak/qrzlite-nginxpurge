<?php

namespace QrzLite\Tests\Unit;

use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Cache\CacheFolder;
use QrzLite\Plugin\System\NginxPurge\Cache\PageSet;
use QrzLite\Plugin\System\NginxPurge\Cache\Problem;
use QrzLite\Plugin\System\NginxPurge\Cache\ProblemException;
use QrzLite\Tests\Support\TempFolders;

/**
 * A targeted purge reads the key in each cache file and deletes only the matching pages, under the same safety rules
 * as a full purge.
 */
final class TargetedPurgeTest extends TestCase
{
    use TempFolders;

    /** A site root that is not near the test folders. */
    private const NO_SITE = '/qrzlite-nginxpurge-no-site';

    private const KEYS = [
        'httpsGETexample.com/',
        'httpsGETexample.com/en/',
        'httpsGETexample.com/blog/news/hello',
        'httpsHEADexample.com/blog/news/hello',
        'httpsGETexample.com/blog/news?start=10',
        'httpsGETexample.com/blog/news/other',
        'httpsGETexample.com/sport',
        'httpsGETexample.com/sport?start=10',
        'httpsGETexample.com/contacts',
    ];

    private static function pages(): PageSet
    {
        return new PageSet(['hello', 'news'], [], ['en']);
    }

    public function testDeletesOnlyTheMatchingPages(): void
    {
        $cache = $this->tempFolder() . '/cache';
        $files = $this->makePages($cache, self::KEYS);

        $folder  = new CacheFolder($cache, self::NO_SITE);
        $deleted = $folder->purgePages(self::pages());

        $this->assertSame(5, $deleted);
        $this->assertSame(0, $folder->failed());

        $kept = [
            $files['httpsGETexample.com/blog/news/other'],
            $files['httpsGETexample.com/contacts'],
            $files['httpsGETexample.com/sport'],
            $files['httpsGETexample.com/sport?start=10'],
        ];
        sort($kept);
        $this->assertSame($kept, $this->filesIn($cache));
    }

    public function testDeletesFilesWithoutAKeyAndKeepsTemporaryFilesAndOtherNames(): void
    {
        $cache = $this->tempFolder() . '/cache';
        $files = $this->makePages($cache, ['httpsGETexample.com/sport']);
        $this->makeFiles($cache, [
            'b/49/' . md5('no key'),
            'c/62/' . md5('temporary') . '.0000000042',
            'a/a3/0000000043',
            'a/a3/notes.txt',
        ]);

        $deleted = (new CacheFolder($cache, self::NO_SITE))->purgePages(self::pages());

        $this->assertSame(1, $deleted);
        $this->assertNotContains('b/49/' . md5('no key'), $this->filesIn($cache));
        $this->assertContains($files['httpsGETexample.com/sport'], $this->filesIn($cache));
        $this->assertContains('c/62/' . md5('temporary') . '.0000000042', $this->filesIn($cache));
        $this->assertContains('a/a3/0000000043', $this->filesIn($cache));
        $this->assertContains('a/a3/notes.txt', $this->filesIn($cache));
    }

    public function testRefusesAWrongFolderLikeAFullPurge(): void
    {
        $folder = $this->makeFiles($this->tempFolder() . '/mixed', ['notes.txt']);
        $this->makePages($folder, ['httpsGETexample.com/blog/news/hello']);

        try {
            (new CacheFolder($folder, self::NO_SITE))->purgePages(self::pages());
            $this->fail('A folder with other files must be refused');
        } catch (ProblemException $e) {
            $this->assertSame(Problem::FOREIGN, $e->problem->code);
        }

        $this->assertCount(2, $this->filesIn($folder));
    }

    public function testNeverFollowsASymlinkInside(): void
    {
        $outside = $this->tempFolder() . '/outside';
        $this->makePages($outside, ['httpsGETexample.com/blog/news/hello']);
        $cache = $this->tempFolder() . '/cache';
        $this->makePages($cache, ['httpsGETexample.com/sport']);
        $hash   = md5('httpsGETexample.com/blog/news/hello');
        $target = $outside . '/' . substr($hash, -1) . '/' . substr($hash, -3, 2);
        $sport  = md5('httpsGETexample.com/sport');
        $level1 = $cache . '/' . substr($sport, -1);
        // A level folder and a cache file inside the cache that are links to pages outside it
        $this->symlinkOrSkip($target, $level1 . '/' . (substr($sport, -3, 2) === 'ff' ? 'fe' : 'ff'));
        $this->symlinkOrSkip($target . '/' . $hash, $level1 . '/' . $hash);

        $deleted = (new CacheFolder($cache, self::NO_SITE))->purgePages(self::pages());

        $this->assertSame(0, $deleted);
        $this->assertCount(1, $this->filesIn($outside));
    }

    public function testReadsTheKey(): void
    {
        $cache = $this->tempFolder() . '/cache';
        $files = $this->makePages($cache, ['httpsGETexample.com/a?b=c']);

        $this->assertSame('httpsGETexample.com/a?b=c', CacheFolder::key($cache . '/' . $files['httpsGETexample.com/a?b=c']));
    }

    public function testReadsAKeyAfterALongHeader(): void
    {
        $file = $this->tempFolder() . '/long';
        file_put_contents($file, str_repeat("\x00", 9000) . "\nKEY: " . str_repeat('k', 5000) . "\nrest");

        $this->assertSame(str_repeat('k', 5000), CacheFolder::key($file));
    }

    public function testNoKeyWithoutTheKeyLine(): void
    {
        $folder = $this->tempFolder();
        file_put_contents($folder . '/none', str_repeat('x', 70000));
        file_put_contents($folder . '/open', "header\nKEY: no end of line");
        file_put_contents($folder . '/empty', '');

        $this->assertNull(CacheFolder::key($folder . '/none'));
        $this->assertNull(CacheFolder::key($folder . '/open'));
        $this->assertNull(CacheFolder::key($folder . '/empty'));
        $this->assertNull(CacheFolder::key($folder . '/missing'));
    }
}
