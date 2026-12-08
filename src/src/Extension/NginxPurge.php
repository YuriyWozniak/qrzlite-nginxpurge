<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Document\Document;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseDriver;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use QrzLite\Plugin\System\NginxPurge\Cache\CacheFolder;
use QrzLite\Plugin\System\NginxPurge\Cache\PageSet;
use QrzLite\Plugin\System\NginxPurge\Content\Articles;

/**
 * Empties the nginx page cache (fastcgi_cache or proxy_cache) and Joomla's own page cache when something a
 * visitor sees changes: content, menus, modules, plugins, templates and settings, System - Clear Cache, and the
 * console commands cache:clean and core:update.
 *
 * In the "full" mode (the default) the whole cache is emptied, because menus, category lists, modules and search
 * change with almost any edit. In the "articles" mode a request that changes only articles (save, delete, state,
 * featured) deletes only their pages (see Content\Articles) and the extra pages of the settings; anything else, more
 * articles than the limit, or an error on the way, still empties the whole cache. Joomla's own page cache is always
 * emptied whole.
 *
 * It runs at most once per request, at shutdown, after the change is saved.
 *
 * Background jobs that change nothing a visitor sees do not empty it:
 * - Scheduled Task runs: Task Notification saves a com_scheduler log row after every task;
 * - the console command update:extensions:check, which cleans the "_system" cache group.
 * "_system" counts everywhere else: Global Configuration, template styles, languages and core:update clean it too.
 */
final class NginxPurge extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
    use DatabaseAwareTrait;

    /** The console command that checks for updates; it cleans "_system" only. */
    private const UPDATE_CHECK = 'update:extensions:check';

    /** The contexts of articles: the administrator, and the edit form on the site. */
    private const ARTICLE_CONTEXTS = ['com_content.article', 'com_content.form'];

    /** The cache groups that the article model cleans after each change. */
    private const ARTICLE_GROUPS = [
        'com_content', 'mod_articles', 'mod_articles_archive', 'mod_articles_categories', 'mod_articles_category',
        'mod_articles_latest', 'mod_articles_news', 'mod_articles_popular',
    ];

    /** The default of the article limit. */
    private const LIMIT = 50;

    private bool $queued = false;

    private bool $inTask = false;

    /** Something in this request needs the whole cache emptied. */
    private bool $full = false;

    /** The articles this request changed, in the "articles" mode. */
    private ?Articles $articles = null;

    /** @var callable(callable): mixed */
    private $defer = 'register_shutdown_function';

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentAfterSave'           => 'queue',   // articles, categories, menu items, modules, contacts ...
            'onContentAfterDelete'         => 'queue',
            'onContentChangeState'         => 'queue',   // publish, unpublish, archive, trash
            'onExtensionAfterSave'         => 'queue',   // module, plugin, template and component settings
            'onExtensionAfterDelete'       => 'queue',
            'onContentCleanCache'          => 'queue',   // any model that cleans its cache after a change
            'onAfterPurge'                 => 'queue',   // System - Clear Cache, cache:clean
            'onContentAfterChangeFeatured' => 'queue',
            'onContentBeforeSave'          => 'remember',
            'onContentBeforeDelete'        => 'remember',
            'onExecuteTask'                => 'onExecuteTask',
            'onAfterDispatch'              => 'onAfterDispatch',
        ];
    }

    /**
     * Sets what runs the purge later; register_shutdown_function unless a test replaces it.
     *
     * @param   callable(callable): mixed  $defer
     *
     * @internal
     */
    public function setDeferrer(callable $defer): void
    {
        $this->defer = $defer;
    }

    /**
     * A Scheduled Task starts: nothing in the rest of this request empties the cache.
     */
    public function onExecuteTask(?EventInterface $event = null): void
    {
        $this->inTask = true;
    }

    /**
     * Something changed: empty the cache at the end of the request.
     */
    public function queue(?EventInterface $event = null): void
    {
        if ($this->isRoutine($event)) {
            return;
        }

        if (!$this->full && !$this->collect($event)) {
            $this->full = true;
        }

        if ($this->queued) {
            return;
        }

        $this->queued = true;
        \call_user_func($this->defer, [$this, 'purge']);
    }

    /**
     * An article is about to be saved or deleted: in the "articles" mode, its pages before the change are found now.
     */
    public function remember(?EventInterface $event = null): void
    {
        if ($this->full || $event === null || !$this->isArticle($event) || $event->getArgument('isNew', false)) {
            return;
        }

        $id = $this->subjectId($event);

        if ($id === 0) {
            return;
        }

        try {
            $this->articles()->remember($id);
        } catch (\Throwable $e) {
            error_log('QrzLite nginx Cache Purge: the whole cache is emptied, ' . $e->getMessage());
            $this->full = true;
        }
    }

    /**
     * Empties the nginx cache folder (or deletes the pages of the changed articles) and Joomla's page cache. Does
     * nothing when the folder is not usable.
     */
    public function purge(): void
    {
        $folder  = $this->folder();
        $problem = $folder->check();

        if ($problem !== null) {
            error_log('QrzLite nginx Cache Purge: nothing purged, ' . $problem->message());

            return;
        }

        try {
            $pages = $this->pages();

            if ($pages === null) {
                $folder->purge();
            } else {
                $folder->purgePages($pages);
            }

            if ($folder->failed() > 0) {
                error_log('QrzLite nginx Cache Purge: ' . $folder->failed() . ' files or folders in ' . $folder->path()
                    . ' could not be deleted or read; PHP must run as the user of nginx');
            }
        } catch (\Throwable $e) {
            error_log('QrzLite nginx Cache Purge: ' . $e->getMessage());
        }

        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('output', ['defaultgroup' => 'page'])
                ->clean('page');
        } catch (\Throwable $e) {
            error_log('QrzLite nginx Cache Purge (Joomla page cache): ' . $e->getMessage());
        }
    }

    /**
     * Warns Super Users in the administrator while the cache folder is not usable.
     */
    public function onAfterDispatch(?EventInterface $event = null): void
    {
        $app = $this->getApplication();

        if (!$app instanceof CMSWebApplicationInterface || !$app->isClient('administrator')) {
            return;
        }

        /** @var Document|null $document Null before the application dispatches */
        $document = $app->getDocument();
        $user     = $app->getIdentity();

        if ($document === null || $document->getType() !== 'html' || $user === null || !$user->authorise('core.admin')) {
            return;
        }

        $problem = $this->folder()->check();

        if ($problem === null) {
            return;
        }

        $this->loadLanguage();
        $app->enqueueMessage(
            Text::sprintf(
                'PLG_SYSTEM_QRZLITENGINXPURGE_PROBLEM_' . $problem->code,
                htmlspecialchars($problem->path, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($problem->detail, ENT_QUOTES, 'UTF-8')
            ) . ' ' . Text::_('PLG_SYSTEM_QRZLITENGINXPURGE_PROBLEM_HELP'),
            'warning'
        );
    }

    private function folder(): CacheFolder
    {
        return new CacheFolder((string) $this->params->get('path', ''), JPATH_ROOT);
    }

    /**
     * The pages to delete, or null to empty the whole cache.
     */
    private function pages(): ?PageSet
    {
        if ($this->full || $this->articles === null || $this->articles->count() === 0) {
            return null;
        }

        try {
            $extra = preg_split('/\R/', (string) $this->params->get('pages', '')) ?: [];

            return $this->articles->pages($extra);
        } catch (\Throwable $e) {
            error_log('QrzLite nginx Cache Purge: the whole cache is emptied, ' . $e->getMessage());

            return null;
        }
    }

    /**
     * In the "articles" mode, whether the event changes only articles that are collected, and within the limit:
     * then it needs no purge of the whole cache.
     */
    private function collect(?EventInterface $event): bool
    {
        if ($event === null || !$this->targeted()) {
            return false;
        }

        if ($event->getName() === 'onContentCleanCache') {
            return \in_array($event->getArgument('defaultgroup', ''), self::ARTICLE_GROUPS, true);
        }

        if (!$this->isArticle($event)) {
            return false;
        }

        $ids = match ($event->getName()) {
            'onContentAfterSave', 'onContentAfterDelete' => [$this->subjectId($event)],
            'onContentChangeState'                       => (array) $event->getArgument('subject', []),
            'onContentAfterChangeFeatured'               => (array) $event->getArgument('pks', []),
            default                                      => [],
        };
        $ids = array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0);

        if ($ids === []) {
            return false;
        }

        try {
            $articles = $this->articles();
        } catch (\Throwable $e) {
            error_log('QrzLite nginx Cache Purge: the whole cache is emptied, ' . $e->getMessage());

            return false;
        }

        foreach ($ids as $id) {
            $articles->add($id);
        }

        return $articles->count() <= max(1, (int) $this->params->get('limit', self::LIMIT));
    }

    private function targeted(): bool
    {
        return $this->params->get('mode', 'full') === 'articles';
    }

    private function isArticle(EventInterface $event): bool
    {
        $context = $event->getArgument('context') ?? $event->getArgument('extension');

        return $this->targeted() && \in_array($context, self::ARTICLE_CONTEXTS, true);
    }

    /**
     * The id of the event's item (a table), or 0.
     */
    private function subjectId(EventInterface $event): int
    {
        $subject = $event->getArgument('subject');

        return \is_object($subject) ? (int) ($subject->id ?? 0) : 0;
    }

    private function articles(): Articles
    {
        if ($this->articles === null) {
            $db = $this->getDatabase();

            if (!$db instanceof DatabaseDriver) {
                throw new \RuntimeException('the database is not a Joomla database driver');
            }

            $this->articles = new Articles($db);
        }

        return $this->articles;
    }

    /**
     * True for the events of the background jobs that change nothing a visitor sees.
     */
    private function isRoutine(?EventInterface $event): bool
    {
        if ($this->inTask) {
            return true;
        }

        if ($event === null) {
            return false;
        }

        $context = $event->getArgument('context', '');

        if (\is_string($context) && str_starts_with($context, 'com_scheduler.')) {
            return true;
        }

        if ($event->getName() !== 'onContentCleanCache') {
            return false;
        }

        $group = $event->getArgument('defaultgroup', '');

        return $group === 'com_scheduler' || ($group === '_system' && $this->command() === self::UPDATE_CHECK);
    }

    /**
     * The name of the console command that runs, or '' outside the console.
     */
    private function command(): string
    {
        $app = $this->getApplication();

        if (!$app instanceof ConsoleApplication) {
            return '';
        }

        $name = (string) $app->getConsoleInput()->getFirstArgument();

        try {
            if ($name !== '' && $app->hasCommand($name)) {
                $name = (string) $app->getCommand($name)->getName();
            }
        } catch (\Throwable) {
            // An unknown command: keep the name as typed.
        }

        return $name;
    }
}
