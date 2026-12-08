<?php

namespace QrzLite\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Content\Articles;
use QrzLite\Tests\Support\SampleSite;

/**
 * The pages that show a changed article, found in the site's tables (tests/Support/SampleSite.php).
 */
final class ArticlesTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function helloPages(): array
    {
        return [
            'the article'                 => ['/blog/news/hello', true],
            'the article, in English'     => ['/en/blog/news/hello', true],
            'the article, with its id'    => ['/blog/news/5-hello.html', true],
            'its menu item'               => ['/company/about', true],
            'its menu item, in Ukrainian' => ['/uk/company/about?tmpl=component&print=1', true],
            'its category, page 2'        => ['/blog/news?start=10', true],
            'its category feed'           => ['/blog/news.feed?type=rss', true],
            'the parent category'         => ['/blog?start=20', true],
            'the parent category, by id'  => ['/component/content/category/8-blog', true],
            'its tag'                     => ['/component/tags/tag/sport', true],
            'its tag menu item'           => ['/sport-tag', true],
            'featured articles'           => ['/featured', true],
            'the archive'                 => ['/archive?month=12', true],
            'the home page'               => ['/', true],
            'the home page in English'    => ['/en/', true],
            'the home page, page 2'       => ['/uk?start=4', true],
            'an extra page'               => ['/latest', true],
            'another article'             => ['/other/other-article', false],
            'another article menu item'   => ['/contacts', false],
            'a sister category'           => ['/blog/events', false],
            'another category'            => ['/other-cat', false],
            'another tag'                 => ['/music-tag', false],
            'a contact with the same id'  => ['/write-to-us', false],
            'the list of tags'            => ['/all-tags', false],
            'the list of categories'      => ['/categories', false],
        ];
    }

    #[DataProvider('helloPages')]
    public function testThePagesOfAChangedArticle(string $uri, bool $deleted): void
    {
        $articles = new Articles(SampleSite::database());
        $articles->add(5);

        $this->assertSame($deleted, $articles->pages(['/latest'])->matches('httpsGETexample.com' . $uri));
    }

    public function testCountsTheArticles(): void
    {
        $articles = new Articles(SampleSite::database());
        $articles->add(5);
        $articles->add(6);
        $articles->add(5);
        $articles->remember(7);

        $this->assertSame(2, $articles->count());
    }

    public function testTheOldPagesOfAMovedAndRenamedArticle(): void
    {
        $db       = SampleSite::database();
        $articles = new Articles($db);

        $articles->remember(7);
        $db->setQuery("UPDATE jt_content SET alias = 'renamed', catid = 9 WHERE id = 7")->execute();
        $db->setQuery('DELETE FROM jt_contentitem_tag_map')->execute();
        $articles->add(7);
        $pages = $articles->pages();

        foreach (['/other/moved', '/other-cat', '/other', '/blog/news/renamed', '/blog/news', '/blog'] as $uri) {
            $this->assertTrue($pages->matches('httpsGETexample.com' . $uri), $uri);
        }

        $this->assertFalse($pages->matches('httpsGETexample.com/blog/events'));
    }

    public function testADeletedArticleIsKnownFromBefore(): void
    {
        $db       = SampleSite::database();
        $articles = new Articles($db);

        $articles->remember(6);
        $db->setQuery('DELETE FROM jt_content WHERE id = 6')->execute();
        $db->setQuery('DELETE FROM jt_contentitem_tag_map WHERE content_item_id = 6')->execute();
        $articles->add(6);
        $pages = $articles->pages();

        foreach (['/other/other-article', '/contacts', '/other-cat', '/music-tag', '/'] as $uri) {
            $this->assertTrue($pages->matches('httpsGETexample.com' . $uri), $uri);
        }

        $this->assertFalse($pages->matches('httpsGETexample.com/blog/news/hello'));
    }

    public function testAnArticleThatIsNotThereFindsOnlyTheHomePagesAndTheCommonOnes(): void
    {
        $articles = new Articles(SampleSite::database());
        $articles->add(999);
        $pages = $articles->pages();

        $this->assertTrue($pages->matches('httpsGETexample.com/en'));
        $this->assertTrue($pages->matches('httpsGETexample.com/featured'));
        $this->assertFalse($pages->matches('httpsGETexample.com/blog/news/hello'));
        $this->assertFalse($pages->matches('httpsGETexample.com/blog'));
    }

    public function testNoArticles(): void
    {
        $pages = (new Articles(SampleSite::database()))->pages();

        $this->assertTrue($pages->matches('httpsGETexample.com/'));
        $this->assertFalse($pages->matches('httpsGETexample.com/blog'));
    }
}
