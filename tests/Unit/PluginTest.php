<?php

namespace QrzLite\Tests\Unit;

use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Document\Document;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Event\Cache\AfterPurgeEvent;
use Joomla\CMS\Event\Model\AfterChangeStateEvent;
use Joomla\CMS\Event\Model\AfterCleanCacheEvent;
use Joomla\CMS\Event\Model\AfterDeleteEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\User\User;
use Joomla\Console\Command\AbstractCommand;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Extension\NginxPurge;
use QrzLite\Tests\Support\TempFolders;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Which events empty the cache, once per request; and the warning in the administrator.
 */
final class PluginTest extends TestCase
{
    use TempFolders;

    private string $log = '';

    private string $oldLog = '';

    /** @var list<callable> */
    private array $deferred = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->log    = $this->tempFolder() . '/php-errors.log';
        $this->oldLog = (string) \ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->oldLog);
        (new \ReflectionProperty(Factory::class, 'language'))->setValue(null, null);
        parent::tearDown();
    }

    /**
     * A cache file name: the MD5 of a cache key.
     */
    private static function key(): string
    {
        return md5('httpsGETexample.com/');
    }

    private function plugin(string $path = ''): NginxPurge
    {
        $plugin = new NginxPurge(['name' => 'qrzlitenginxpurge', 'type' => 'system', 'params' => ['path' => $path]]);
        $plugin->setDeferrer(function (callable $purge): void {
            $this->deferred[] = $purge;
        });

        return $plugin;
    }

    /**
     * A console application that runs the command in $argv.
     *
     * @param  list<string>  $argv
     */
    private function console(array $argv): ConsoleApplication&MockObject
    {
        $app = $this->createMock(ConsoleApplication::class);
        $app->method('getConsoleInput')->willReturn(new ArgvInput($argv));
        $app->method('isClient')->willReturnCallback(static fn (string $client): bool => $client === 'cli');

        return $app;
    }

    private static function save(string $name, string $context): EventInterface
    {
        return new AfterSaveEvent($name, ['context' => $context, 'subject' => new \stdClass(), 'isNew' => false, 'data' => []]);
    }

    private static function clean(string $group): EventInterface
    {
        return new AfterCleanCacheEvent('onContentCleanCache', ['defaultgroup' => $group, 'cachebase' => '/x', 'result' => true]);
    }

    /**
     * @return array<string, array{\Closure(): EventInterface, list<string>, bool}>
     */
    public static function events(): array
    {
        $cli = ['cli/joomla.php'];

        return [
            // A visitor sees these.
            'article saved'                  => [static fn () => self::save('onContentAfterSave', 'com_content.article'), [], true],
            'category saved'                 => [static fn () => self::save('onContentAfterSave', 'com_categories.category'), [], true],
            'menu item saved'                => [static fn () => self::save('onContentAfterSave', 'com_menus.item'), [], true],
            'module saved'                   => [static fn () => self::save('onExtensionAfterSave', 'com_modules.module'), [], true],
            'plugin saved'                   => [static fn () => self::save('onExtensionAfterSave', 'com_plugins.plugin'), [], true],
            'template style saved'           => [static fn () => self::save('onExtensionAfterSave', 'com_templates.style'), [], true],
            'component options saved'        => [static fn () => self::save('onExtensionAfterSave', 'com_config.component'), [], true],
            'article deleted'                => [static fn () => new AfterDeleteEvent('onContentAfterDelete', ['context' => 'com_content.article', 'subject' => new \stdClass()]), [], true],
            'module deleted'                 => [static fn () => new AfterDeleteEvent('onExtensionAfterDelete', ['context' => 'com_modules.module', 'subject' => new \stdClass()]), [], true],
            'article unpublished'            => [static fn () => new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_content.article', 'subject' => [1], 'value' => 0]), [], true],
            'com_content cache cleaned'      => [static fn () => self::clean('com_content'), [], true],
            'Global Configuration (_system)' => [static fn () => self::clean('_system'), [], true],
            'core:update (_system)'          => [static fn () => self::clean('_system'), [...$cli, 'core:update', '-n'], true],
            'Clear Cache'                    => [static fn () => new AfterPurgeEvent('onAfterPurge'), [], true],
            'cache:clean'                    => [static fn () => new AfterPurgeEvent('onAfterPurge'), [...$cli, 'cache:clean'], true],
            'a legacy event without context' => [static fn () => new Event('onContentAfterSave'), [], true],

            // Routine jobs: a visitor sees nothing new.
            'update check (_system)'     => [static fn () => self::clean('_system'), [...$cli, 'update:extensions:check'], false],
            'update check, option first' => [static fn () => self::clean('_system'), [...$cli, '-n', 'update:extensions:check'], false],
            'update check, option last'  => [static fn () => self::clean('_system'), [...$cli, 'update:extensions:check', '-n'], false],
            'scheduler log saved'        => [static fn () => self::save('onContentAfterSave', 'com_scheduler.log'), [], false],
            'scheduler task saved'       => [static fn () => self::save('onContentAfterSave', 'com_scheduler.task'), [], false],
            'scheduler task state'       => [static fn () => new AfterChangeStateEvent('onContentChangeState', ['context' => 'com_scheduler.task', 'subject' => [1], 'value' => 1]), [], false],
            'scheduler cache cleaned'    => [static fn () => self::clean('com_scheduler'), [], false],
            'scheduler cache, console'   => [static fn () => self::clean('com_scheduler'), [...$cli, 'scheduler:run', '--id=2'], false],
        ];
    }

    /**
     * @param  \Closure(): EventInterface  $event
     * @param  list<string>                $argv  The console command, or none for a web request
     */
    #[DataProvider('events')]
    public function testWhichEventsEmptyTheCache(\Closure $event, array $argv, bool $purges): void
    {
        $plugin = $this->plugin();

        if ($argv) {
            $plugin->setApplication($this->console($argv));
        }

        $plugin->queue($event());

        $this->assertCount($purges ? 1 : 0, $this->deferred);
    }

    public function testAQueueWithoutAnEventEmptiesTheCache(): void
    {
        $this->plugin()->queue();

        $this->assertCount(1, $this->deferred);
    }

    public function testTheUpdateCheckByItsAlias(): void
    {
        $command = $this->createMock(AbstractCommand::class);
        $command->method('getName')->willReturn('update:extensions:check');

        $app = $this->console(['cli/joomla.php', 'update:check-alias']);
        $app->method('hasCommand')->willReturn(true);
        $app->method('getCommand')->willReturn($command);

        $plugin = $this->plugin();
        $plugin->setApplication($app);
        $plugin->queue(self::clean('_system'));

        $this->assertCount(0, $this->deferred);
    }

    public function testACommandThatCannotBeLoadedStillEmptiesTheCache(): void
    {
        $app = $this->console(['cli/joomla.php', 'broken:command']);
        $app->method('hasCommand')->willReturn(true);
        $app->method('getCommand')->willThrowException(new \RuntimeException('cannot load'));

        $plugin = $this->plugin();
        $plugin->setApplication($app);
        $plugin->queue(self::clean('_system'));

        $this->assertCount(1, $this->deferred);
    }

    public function testLogsWhatItCannotDelete(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' || (\function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('Folder permissions are not checked on Windows or as root');
        }

        $cache = $this->makeFiles($this->tempFolder() . '/cache', ['b/49/' . self::key()]);
        chmod($cache . '/b/49', 0555);

        try {
            $this->plugin($cache)->purge();
        } finally {
            chmod($cache . '/b/49', 0755);
        }

        $this->assertStringContainsString('1 files or folders in ' . $cache . ' could not be deleted', (string) file_get_contents($this->log));
    }

    public function testEmptiesOncePerRequest(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::save('onContentAfterSave', 'com_content.article'));
        $plugin->queue(self::clean('com_content'));
        $plugin->queue(new AfterPurgeEvent('onAfterPurge'));

        $this->assertCount(1, $this->deferred);
    }

    public function testARoutineEventDoesNotUseUpTheRequest(): void
    {
        $plugin = $this->plugin();
        $plugin->queue(self::save('onContentAfterSave', 'com_scheduler.log'));
        $plugin->queue(self::save('onContentAfterSave', 'com_content.article'));

        $this->assertCount(1, $this->deferred);
    }

    public function testNothingEmptiesTheCacheOnceAScheduledTaskRuns(): void
    {
        $plugin = $this->plugin();
        $plugin->setApplication($this->console(['cli/joomla.php', 'scheduler:run', '--id=2']));
        $plugin->onExecuteTask(new Event('onExecuteTask'));
        $plugin->queue(self::save('onContentAfterSave', 'com_content.article'));
        $plugin->queue(new AfterPurgeEvent('onAfterPurge'));
        $plugin->queue(self::clean('_system'));

        $this->assertCount(0, $this->deferred);
    }

    public function testListensToTheEvents(): void
    {
        $events = NginxPurge::getSubscribedEvents();

        foreach (['onContentAfterSave', 'onContentAfterDelete', 'onContentChangeState', 'onExtensionAfterSave', 'onExtensionAfterDelete', 'onContentCleanCache', 'onAfterPurge'] as $name) {
            $this->assertSame('queue', $events[$name] ?? null, $name);
        }

        foreach ($events as $method) {
            $this->assertTrue(method_exists(NginxPurge::class, $method), $method);
        }
    }

    public function testPurgesTheNginxCache(): void
    {
        $cache = $this->makeFiles($this->tempFolder() . '/cache', ['b/49/' . self::key(), 'c/62/' . self::key() . '.0000000001']);
        $this->plugin($cache)->purge();

        $this->assertSame([], $this->filesIn($cache));
    }

    public function testPurgesNothingWhenTheFolderIsWrong(): void
    {
        $folder = $this->makeFiles($this->tempFolder() . '/site', ['index.php', 'b/49/' . self::key()]);
        $this->plugin($folder)->purge();
        $this->plugin('')->purge();

        $this->assertSame(['b/49/' . self::key(), 'index.php'], $this->filesIn($folder));
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('nothing purged, the nginx cache folder "' . $folder . '" holds "index.php"', $log);
        $this->assertStringContainsString('nothing purged, no nginx cache folder is set', $log);
    }

    /**
     * An administrator application with a Super User (or not) and a document.
     */
    private function administrator(bool $superUser = true, string $client = 'administrator', ?Document $document = null): CMSWebApplicationInterface&MockObject
    {
        $language = new Language('en-GB');
        $language->load('plg_system_qrzlitenginxpurge', SRC_PATH, 'en-GB', true, false);
        Factory::$language = $language;

        $user = $this->createMock(User::class);
        $user->method('authorise')->willReturnCallback(static fn (string $action): bool => $superUser && $action === 'core.admin');

        $app = $this->createMock(CMSWebApplicationInterface::class);
        $app->method('isClient')->willReturnCallback(static fn (string $name): bool => $name === $client);
        $app->method('getDocument')->willReturn($document ?? new HtmlDocument());
        $app->method('getIdentity')->willReturn($user);
        $app->method('getLanguage')->willReturn($language);

        return $app;
    }

    public function testWarnsSuperUsersWhileTheFolderIsWrong(): void
    {
        $app    = $this->administrator();
        $plugin = $this->plugin($this->tempFolder() . '/missing');
        $plugin->setApplication($app);

        $app->expects($this->once())->method('enqueueMessage')->with(
            $this->logicalAnd(
                $this->stringContains('QrzLite nginx Cache Purge does nothing: the nginx cache folder <code>' . $this->tempFolder() . '/missing</code> does not exist'),
                $this->stringContains('System → Plugins')
            ),
            'warning'
        );

        $plugin->onAfterDispatch();
    }

    public function testWarnsWhenNoFolderIsSet(): void
    {
        $app    = $this->administrator();
        $plugin = $this->plugin();
        $plugin->setApplication($app);

        $app->expects($this->once())->method('enqueueMessage')
            ->with($this->stringContains('no nginx cache folder is set'), 'warning');

        $plugin->onAfterDispatch();
    }

    public function testTheWarningEscapesThePath(): void
    {
        $app    = $this->administrator();
        $plugin = $this->plugin('/<b>x</b>');
        $plugin->setApplication($app);

        $app->expects($this->once())->method('enqueueMessage')
            ->with($this->stringContains('&lt;b&gt;x&lt;/b&gt;'), 'warning');

        $plugin->onAfterDispatch();
    }

    /**
     * @return array<string, array{bool, string, bool}>
     */
    public static function noWarning(): array
    {
        return [
            'not a Super User' => [false, 'administrator', false],
            'the site'         => [true, 'site', false],
            'not HTML'         => [true, 'administrator', true],
        ];
    }

    #[DataProvider('noWarning')]
    public function testWarnsNobodyElse(bool $superUser, string $client, bool $json): void
    {
        $document = null;

        if ($json) {
            $document = $this->createMock(Document::class);
            $document->method('getType')->willReturn('json');
        }

        $app    = $this->administrator($superUser, $client, $document);
        $plugin = $this->plugin();
        $plugin->setApplication($app);

        $app->expects($this->never())->method('enqueueMessage');
        $plugin->onAfterDispatch();
    }

    public function testNoWarningWhenTheFolderIsRight(): void
    {
        $cache  = $this->makeFiles($this->tempFolder() . '/cache', ['b/49/' . self::key()]);
        $app    = $this->administrator();
        $plugin = $this->plugin($cache);
        $plugin->setApplication($app);

        $app->expects($this->never())->method('enqueueMessage');
        $plugin->onAfterDispatch();
    }

    public function testNoWarningInTheConsole(): void
    {
        $plugin = $this->plugin();
        $plugin->setApplication($this->console(['cli/joomla.php', 'cache:clean']));
        $plugin->onAfterDispatch();

        $this->assertSame([], $this->deferred);
    }
}
