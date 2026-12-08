<?php

namespace QrzLite\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Cache\PageSet;

/**
 * Which cache keys a targeted purge deletes.
 */
final class PageSetTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function uris(): array
    {
        return [
            'scheme, method, host'   => ['httpsGETexample.com/en/news?start=10', '/en/news?start=10'],
            'scheme://host'          => ['https://example.com/news', '/news'],
            'host only'              => ['example.com/', '/'],
            'host and port'          => ['example.com:8443/news', '/news'],
            'method and uri'         => ['GET/news', '/news'],
            'uri only'               => ['/news', '/news'],
            'a URL in the query'     => ['httpsGETexample.com/go?to=https://other.org/x', '/go?to=https://other.org/x'],
            'no path'                => ['httpsGETexample.com', null],
            'scheme://host, no path' => ['https://example.com', null],
        ];
    }

    #[DataProvider('uris')]
    public function testFindsTheUrlInAKey(string $key, ?string $uri): void
    {
        $this->assertSame($uri, PageSet::uri($key));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function paths(): array
    {
        return [
            'root'                => ['/', []],
            'root with a query'   => ['/?start=10', []],
            'only a query'        => ['?start=10', []],
            'index.php'           => ['/index.php', []],
            'index.php and query' => ['/index.php?option=com_content&view=article&id=5', []],
            'index.php path'      => ['/index.php/en/news', ['en', 'news']],
            'suffix'              => ['/en/news/hello.html', ['en', 'news', 'hello']],
            'feed suffix'         => ['/news.feed?type=rss', ['news']],
            'trailing slash'      => ['/en/', ['en']],
            'double slashes'      => ['//news//hello', ['news', 'hello']],
            'dot segment'         => ['/./news', ['news']],
            'percent-encoded'     => ['/%D0%BD%D0%BE%D0%B2%D0%B8%D0%BD%D0%B8', ['новини']],
            'upper case'          => ['/News/Hello', ['news', 'hello']],
            'fragment'            => ['/news#top', ['news']],
            'only a suffix'       => ['/.html', []],
        ];
    }

    /**
     * @param  list<string>  $segments
     */
    #[DataProvider('paths')]
    public function testSplitsAPath(string $uri, array $segments): void
    {
        $this->assertSame($segments, PageSet::segments($uri));
    }

    /**
     * @return array<string, array{string|null, bool}>
     */
    public static function keys(): array
    {
        $k = static fn (string $uri): string => 'httpsGETexample.com' . $uri;

        return [
            // home pages
            'home'                     => [$k('/'), true],
            'home, other host'         => ['httpsGETwww.example.com/', true],
            'home, HEAD'               => ['httpsHEADexample.com/', true],
            'home of a language'       => [$k('/en/'), true],
            'home of a language, no /' => [$k('/uk'), true],
            'home, page 2'             => [$k('/?start=10'), true],
            'index.php'                => [$k('/index.php'), true],
            'not SEF: every page'      => [$k('/index.php?option=com_content&view=article&id=6'), true],
            // names
            'the article'              => [$k('/en/blog/news/hello'), true],
            'the article, with id'     => [$k('/blog/news/5-hello'), true],
            'the article, suffix'      => [$k('/blog/news/hello.html'), true],
            'the article, print'       => [$k('/blog/news/hello?tmpl=component&print=1'), true],
            'the article, other route' => [$k('/component/content/article/hello?catid=9&Itemid=101'), true],
            'the article, encoded'     => [$k('/uk/%D0%BF%D1%80%D0%B8%D0%B2%D1%96%D1%82'), true],
            'the category, page 2'     => [$k('/blog/news?start=10'), true],
            'the category feed'        => [$k('/blog/news.feed?type=rss'), true],
            // menu paths
            'a menu item'           => [$k('/company/about'), true],
            'a menu item, language' => [$k('/en/company/about'), true],
            'only the end of it'    => [$k('/about'), false],
            // extra paths
            'an extra page'          => [$k('/latest'), true],
            'an extra page, suffix'  => [$k('/latest.html?start=5'), true],
            'below an extra page'    => [$k('/latest/more'), false],
            'an extra section'       => [$k('/archive'), true],
            'below an extra section' => [$k('/archive/2026/12'), true],
            'an extra URL'           => [$k('/from-url'), true],
            // others stay
            'another article'          => [$k('/blog/news/other'), false],
            'a page below the article' => [$k('/blog/news/hello/more'), false],
            'another category'         => [$k('/sport'), false],
            'a language code deeper'   => [$k('/blog/en'), false],
            // unknown: deleted
            'no key'               => [null, true],
            'a key without a path' => ['httpsGETexample.com', true],
        ];
    }

    #[DataProvider('keys')]
    public function testMatchesTheChangedPages(?string $key, bool $matches): void
    {
        $pages = new PageSet(
            ['hello', '5-hello', 'News', 'привіт', ' '],
            ['company/about', '', '/'],
            ['en', 'uk', ''],
            ['/latest', '', '  ', '# a comment', '/archive/*', 'https://example.com/from-url', 'https://example.com']
        );

        $this->assertSame($matches, $pages->matches($key), (string) $key);
    }

    public function testAnExtraSectionAtTheRootMatchesEverything(): void
    {
        $pages = new PageSet([], [], [], ['/*']);

        $this->assertTrue($pages->matches('httpsGETexample.com/any/page'));
    }

    public function testWithoutNamesOnlyHomePagesMatch(): void
    {
        $pages = new PageSet([]);

        $this->assertTrue($pages->matches('httpsGETexample.com/'));
        $this->assertFalse($pages->matches('httpsGETexample.com/en'));
        $this->assertFalse($pages->matches('httpsGETexample.com/news'));
    }
}
