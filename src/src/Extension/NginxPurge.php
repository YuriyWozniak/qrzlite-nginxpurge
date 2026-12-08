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
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use QrzLite\Plugin\System\NginxPurge\Cache\CacheFolder;

/**
 * Empties the nginx page cache (fastcgi_cache or proxy_cache) and Joomla's own page cache when something a
 * visitor sees changes: content, menus, modules, plugins, templates and settings, System - Clear Cache, and the
 * console commands cache:clean and core:update. The whole cache is emptied, not single pages, because menus,
 * category lists, modules and search change with almost any edit.
 *
 * It runs at most once per request, at shutdown, after the change is saved.
 *
 * Background jobs that change nothing a visitor sees do not empty it:
 * - Scheduled Task runs: Task Notification saves a com_scheduler log row after every task;
 * - the console command update:extensions:check, which cleans the "_system" cache group.
 * "_system" counts everywhere else: Global Configuration, template styles, languages and core:update clean it too.
 */
final class NginxPurge extends CMSPlugin implements SubscriberInterface
{
    /** The console command that checks for updates; it cleans "_system" only. */
    private const UPDATE_CHECK = 'update:extensions:check';

    private bool $queued = false;

    private bool $inTask = false;

    /** @var callable(callable): mixed */
    private $defer = 'register_shutdown_function';

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentAfterSave'     => 'queue',   // articles, categories, menu items, modules, contacts ...
            'onContentAfterDelete'   => 'queue',
            'onContentChangeState'   => 'queue',   // publish, unpublish, archive, trash
            'onExtensionAfterSave'   => 'queue',   // module, plugin, template and component settings
            'onExtensionAfterDelete' => 'queue',
            'onContentCleanCache'    => 'queue',   // any model that cleans its cache after a change
            'onAfterPurge'           => 'queue',   // System - Clear Cache, cache:clean
            'onExecuteTask'          => 'onExecuteTask',
            'onAfterDispatch'        => 'onAfterDispatch',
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
        if ($this->queued || $this->isRoutine($event)) {
            return;
        }

        $this->queued = true;
        \call_user_func($this->defer, [$this, 'purge']);
    }

    /**
     * Empties the nginx cache folder and Joomla's page cache. Does nothing when the folder is not usable.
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
            $folder->purge();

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
