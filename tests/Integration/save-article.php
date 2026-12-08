<?php

/**
 * Sends the event of a saved article (or of a cleaned cache group) through Joomla's dispatcher, with the system
 * plugins loaded as on a real request, then ends the request: the plugin purges at shutdown.
 *
 *   php tests/Integration/save-article.php /path/to/joomla           # onContentAfterSave, com_content.article
 *   php tests/Integration/save-article.php /path/to/joomla _system   # onContentCleanCache, group _system
 */

if (PHP_SAPI !== 'cli' || $argc < 2 || !is_file($argv[1] . '/configuration.php')) {
    fwrite(STDERR, "Usage: php save-article.php <joomla root> [cache group]\n");
    exit(2);
}

const _JEXEC = 1;

\define('JPATH_BASE', realpath($argv[1]));
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Event\Model\AfterCleanCacheEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;

$container = Factory::getContainer();
$container->alias('session', 'session.cli')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\Console\Application::class);
$dispatcher           = Factory::getApplication()->getDispatcher();

// The console registers the namespaces of the extensions while it boots; this script does it for the plugin.
JLoader::registerNamespace('QrzLite\\Plugin\\System\\NginxPurge', JPATH_PLUGINS . '/system/qrzlitenginxpurge/src');

PluginHelper::importPlugin('system', null, true, $dispatcher);

if (isset($argv[2])) {
    $dispatcher->dispatch('onContentCleanCache', new AfterCleanCacheEvent('onContentCleanCache', [
        'defaultgroup' => $argv[2], 'cachebase' => JPATH_CACHE, 'result' => true,
    ]));
} else {
    $dispatcher->dispatch('onContentAfterSave', new AfterSaveEvent('onContentAfterSave', [
        'context' => 'com_content.article', 'subject' => new stdClass(), 'isNew' => false, 'data' => [],
    ]));
}
