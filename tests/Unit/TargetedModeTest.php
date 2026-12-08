<?php

namespace QrzLite\Tests\Unit;

use Joomla\CMS\Event\Model\AfterChangeStateEvent;
use Joomla\CMS\Event\Model\AfterCleanCacheEvent;
use Joomla\CMS\Event\Model\AfterDeleteEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeDeleteEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Sqlite\SqliteDriver;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;
use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Extension\NginxPurge;
use QrzLite\Tests\Support\SampleSite;
use QrzLite\Tests\Support\TempFolders;

/**
 * The "articles" mode: a request that changes only articles deletes only their pages; anything else, too many
 * articles or an error empties the whole cache, as the "full" mode always does.
 */
final class TargetedModeTest extends TestCase
{
    use TempFolders;

    private const PAGES = [
        'home'      => 'httpsGETexample.com/',
        'hello'     => 'httpsGETexample.com/blog/news/hello',
        'its list'  => 'httpsGETexample.com/blog/news?start=10',
        'contacts'  => 'httpsGETexample.com/contacts',
        'moved'     => 'httpsGETexample.com/other/moved',
        'other cat' => 'httpsGETexample.com/other-cat',
        'sport'     => 'httpsGETexample.com/sport',
        'latest'    => 'httpsGETexample.com/latest',
    ];

    private string $log = '';

    private string $oldLog = '';

    /** @var list<callable> */
    private array $deferred = [];

    private string $cache = '';

    private SqliteDriver $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log    = $this->tempFolder() . '/php-errors.log';
        $this->oldLog = (string) \ini_get('error_log');
        ini_set('error_log', $this->log);
        $this->cache = $this->tempFolder() . '/cache';
        $this->makePages($this->cache, array_values(self::PAGES));
        $this->db = SampleSite::database();
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->oldLog);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function plugin(array $params = ['mode' => 'articles'], bool $database = true): NginxPurge
    {
        $plugin = new NginxPurge(['name' => 'qrzlitenginxpurge', 'type' => 'system', 'params' => ['path' => $this->cache] + $params]);
        $plugin->setDeferrer(function (callable $purge): void {
            $this->deferred[] = $purge;
        });

        if ($database) {
            $plugin->setDatabase($this->db);
        }

        return $plugin;
    }

    /**
     * Runs what the plugin deferred to the end of the request; returns the names of the pages left.
     *
     * @return  list<string>
     */
    private function endRequest(): array
    {
        $this->assertCount(1, $this->deferred, 'one purge per request');
        ($this->deferred[0])();

        $left = [];

        foreach (self::PAGES as $name => $key) {
            $hash = md5($key);

            if (is_file($this->cache . '/' . substr($hash, -1) . '/' . substr($hash, -3, 2) . '/' . $hash)) {
                $left[] = $name;
            }
        }

        return $left;
    }

    private static function article(int $id): object
    {
        return (object) ['id' => $id];
    }

    private static function saved(int $id, string $context = 'com_content.article'): EventInterface
    {
        return new AfterSaveEvent('onContentAfterSave', ['context' => $context, 'subject' => self::article($id), 'isNew' => false, 'data' => []]);
    }

    /**
     * What the article model sends after it saves, publishes, deletes or features articles.
     */
    private static function cleaned(NginxPurge $plugin): void
    {
        foreach (['com_content', 'mod_articles', 'mod_articles_latest'] as $group) {
            $plugin->queue(new AfterCleanCacheEvent('onContentCleanCache', ['defaultgroup' => $group, 'cachebase' => '/x', 'result' => true]));
        }
    }

    public function testAnArticleSavedDeletesOnlyItsPages(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::saved(5));
        self::cleaned($plugin);

        // /sport is the page of its tag
        $this->assertSame(['contacts', 'moved', 'other cat', 'latest'], $this->endRequest());
    }

    public function testTheFullModeEmptiesTheWholeCache(): void
    {
        foreach ([[], ['mode' => 'full'], ['mode' => 'unknown']] as $params) {
            $this->deferred = [];
            $this->makePages($this->cache, array_values(self::PAGES));
            $plugin = $this->plugin($params);
            $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_content.article', 'subject' => self::article(5), 'isNew' => false, 'data' => []]));
            $plugin->queue(self::saved(5));
            self::cleaned($plugin);

            $this->assertSame([], $this->endRequest(), (string) json_encode($params));
        }
    }

    public function testTheExtraPages(): void
    {
        $plugin = $this->plugin(['mode' => 'articles', 'pages' => "/latest\r\n\n/other/*"]);
        $plugin->queue(self::saved(5));

        $this->assertSame(['contacts', 'other cat'], $this->endRequest());
    }

    public function testAnArticleSavedOnTheSite(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::saved(6, 'com_content.form'));

        $this->assertSame(['hello', 'its list', 'moved', 'sport', 'latest'], $this->endRequest());
    }

    public function testAnArticleMovedAndRenamedDeletesItsOldPagesToo(): void
    {
        $plugin = $this->plugin();
        $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_content.article', 'subject' => self::article(7), 'isNew' => false, 'data' => []]));
        $this->db->setQuery("UPDATE jt_content SET alias = 'renamed', catid = 9 WHERE id = 7")->execute();
        $plugin->queue(self::saved(7));
        self::cleaned($plugin);

        $this->assertSame(['hello', 'contacts', 'sport', 'latest'], $this->endRequest());
    }

    public function testAnArticleDeleted(): void
    {
        $plugin = $this->plugin();
        $plugin->remember(new BeforeDeleteEvent('onContentBeforeDelete', ['context' => 'com_content.article', 'subject' => self::article(6)]));
        $this->db->setQuery('DELETE FROM jt_content WHERE id = 6')->execute();
        $plugin->queue(new AfterDeleteEvent('onContentAfterDelete', ['context' => 'com_content.article', 'subject' => self::article(6)]));
        self::cleaned($plugin);

        $this->assertSame(['hello', 'its list', 'moved', 'sport', 'latest'], $this->endRequest());
    }

    public function testArticlesPublishedAndFeatured(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_content.article', 'subject' => [6], 'value' => 1]));
        $plugin->queue(new Event('onContentAfterChangeFeatured', ['extension' => 'com_content.article', 'pks' => ['7'], 'value' => 1]));
        self::cleaned($plugin);

        $this->assertSame(['hello', 'its list', 'sport', 'latest'], $this->endRequest());
    }

    public function testANewArticleHasNothingToRemember(): void
    {
        $plugin = $this->plugin();
        $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_content.article', 'subject' => self::article(0), 'isNew' => true, 'data' => []]));
        $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_content.article', 'subject' => self::article(0), 'isNew' => false, 'data' => []]));
        $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_categories.category', 'subject' => self::article(5), 'isNew' => false, 'data' => []]));
        $plugin->remember();
        $this->db->setQuery("INSERT INTO jt_content VALUES (20, 'new-one', 10)")->execute();
        $plugin->queue(self::saved(20));

        $this->assertSame(['hello', 'its list', 'contacts', 'moved', 'sport', 'latest'], $this->endRequest());
    }

    /**
     * @return array<string, array{\Closure(): list<EventInterface>, array<string, mixed>}>
     */
    public static function wholeCache(): array
    {
        $articles = ['mode' => 'articles'];

        return [
            'an article and a module'      => [static fn () => [self::saved(5), self::saved(1, 'com_modules.module')], $articles],
            'a module and an article'      => [static fn () => [self::saved(1, 'com_modules.module'), self::saved(5)], $articles],
            'a category'                   => [static fn () => [self::saved(9, 'com_categories.category')], $articles],
            'only com_content cleaned'     => [static fn () => [new AfterCleanCacheEvent('onContentCleanCache', ['defaultgroup' => 'com_content', 'cachebase' => '/x', 'result' => true])], $articles],
            'an article and _system'       => [static fn () => [self::saved(5), new AfterCleanCacheEvent('onContentCleanCache', ['defaultgroup' => '_system', 'cachebase' => '/x', 'result' => true])], $articles],
            'an article without an id'     => [static fn () => [new AfterSaveEvent('onContentAfterSave', ['context' => 'com_content.article', 'subject' => new \stdClass(), 'isNew' => false, 'data' => []])], $articles],
            'a state change without ids'   => [static fn () => [new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_content.article', 'subject' => [], 'value' => 1])], $articles],
            'more articles than the limit' => [static fn () => [new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_content.article', 'subject' => [5, 6], 'value' => 0])], ['mode' => 'articles', 'limit' => 1]],
            'over the limit in steps'      => [static fn () => [self::saved(5), self::saved(6), self::saved(7)], ['mode' => 'articles', 'limit' => '2']],
            'an article, then Clear Cache' => [static fn () => [self::saved(5), new Event('onAfterPurge')], $articles],
            'no event'                     => [static fn () => [new Event('onAfterPurge')], $articles],
        ];
    }

    /**
     * @param  \Closure(): list<EventInterface>  $events
     * @param  array<string, mixed>              $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wholeCache')]
    public function testOtherChangesEmptyTheWholeCache(\Closure $events, array $params): void
    {
        $plugin = $this->plugin($params);

        foreach ($events() as $event) {
            $plugin->queue($event);
        }

        $this->assertSame([], $this->endRequest());
    }

    public function testAQueueWithoutAnEventEmptiesTheWholeCache(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::saved(5));
        $plugin->queue();

        $this->assertSame([], $this->endRequest());
    }

    public function testWithinTheLimit(): void
    {
        $plugin = $this->plugin(['mode' => 'articles', 'limit' => 2]);
        $plugin->queue(new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_content.article', 'subject' => [5, 6], 'value' => 0]));

        $this->assertSame(['moved', 'latest'], $this->endRequest());
    }

    public function testRoutineJobsStillPurgeNothing(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::saved(1, 'com_scheduler.log'));
        $plugin->onExecuteTask(new Event('onExecuteTask'));
        $plugin->queue(self::saved(5));

        $this->assertCount(0, $this->deferred);
    }

    public function testWithoutADatabaseTheWholeCacheIsEmptied(): void
    {
        $plugin = $this->plugin(['mode' => 'articles'], false);
        $plugin->remember(new BeforeSaveEvent('onContentBeforeSave', ['context' => 'com_content.article', 'subject' => self::article(5), 'isNew' => false, 'data' => []]));
        $plugin->queue(self::saved(5));

        $this->assertSame([], $this->endRequest());
        $this->assertStringContainsString('the whole cache is emptied', (string) file_get_contents($this->log));
    }

    public function testWithAnotherKindOfDatabaseTheWholeCacheIsEmptied(): void
    {
        $plugin = $this->plugin(['mode' => 'articles'], false);
        $plugin->setDatabase($this->createStub(DatabaseInterface::class));
        $plugin->queue(self::saved(5));

        $this->assertSame([], $this->endRequest());
        $this->assertStringContainsString('not a Joomla database driver', (string) file_get_contents($this->log));
    }

    public function testADatabaseErrorEmptiesTheWholeCache(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::saved(5));
        $this->db->setQuery('DROP TABLE jt_menu')->execute();

        $this->assertSame([], $this->endRequest());
        $this->assertStringContainsString('the whole cache is emptied', (string) file_get_contents($this->log));
    }

    public function testNothingIsDeletedWhenTheFolderIsWrong(): void
    {
        $this->makeFiles($this->cache, ['notes.txt']);
        $plugin = $this->plugin();
        $plugin->queue(self::saved(5));

        $this->assertCount(8, $this->endRequest());
        $this->assertStringContainsString('nothing purged', (string) file_get_contents($this->log));
    }

    public function testListensToTheArticleEvents(): void
    {
        $events = NginxPurge::getSubscribedEvents();

        $this->assertSame('queue', $events['onContentAfterChangeFeatured']);
        $this->assertSame('remember', $events['onContentBeforeSave']);
        $this->assertSame('remember', $events['onContentBeforeDelete']);
    }
}
