<?php

/**
 * Changes articles through Joomla's own models, as the administrator does, with only this plugin loaded among the
 * system plugins: the models send their events (before and after the save, the state change, the cache groups they
 * clean) and the plugin purges at shutdown.
 *
 *   php tests/Integration/articles.php <joomla root> setup                    # categories blog > news, articles; prints "blog news hello other" ids
 *   php tests/Integration/articles.php <joomla root> save <id>                # a new title
 *   php tests/Integration/articles.php <joomla root> move <id> <catid> <alias>
 *   php tests/Integration/articles.php <joomla root> publish <id> <state>     # 1, 0, -2 (trashed)
 *   php tests/Integration/articles.php <joomla root> feature <id>
 *   php tests/Integration/articles.php <joomla root> delete <id>              # must be trashed first
 */

if (PHP_SAPI !== 'cli' || $argc < 3 || !is_file($argv[1] . '/configuration.php')) {
    fwrite(STDERR, "Usage: php articles.php <joomla root> <action> [arguments]\n");
    exit(2);
}

const _JEXEC = 1;

// The models build the site's router, whose application reads the request URL.
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';

\define('JPATH_BASE', realpath($argv[1]));
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;

$container = Factory::getContainer();
$container->alias('session', 'session.cli')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\Console\Application::class);
$app                  = Factory::getApplication();
$app->createExtensionNamespaceMap();

// Only this plugin among the system plugins: some core ones need a web request.
PluginHelper::importPlugin('system', 'qrzlitenginxpurge', true, $app->getDispatcher());

$db    = $container->get(DatabaseInterface::class);
$admin = (int) $db->setQuery('SELECT MIN(id) FROM #__users')->loadResult();
$app->loadIdentity(new User($admin));

/**
 * An administrator model of a component.
 */
function model(string $component, string $name): AdminModel
{
    $model = Factory::getApplication()->bootComponent($component)->getMVCFactory()
        ->createModel($name, 'Administrator', ['ignore_request' => true]);

    if (!$model instanceof AdminModel) {
        throw new RuntimeException("No model $name in $component");
    }

    return $model;
}

/**
 * Saves an item through its model; returns its id.
 *
 * @param  array<string, mixed>  $data
 */
function save(AdminModel $model, array $data): int
{
    if (!$model->save($data)) {
        throw new RuntimeException('Save failed: ' . $model->getError());
    }

    return (int) $model->getState($model->getName() . '.id');
}

function check(bool $done, AdminModel $model, string $what): void
{
    if (!$done) {
        throw new RuntimeException("$what failed: " . $model->getError());
    }
}

$article = static fn (): AdminModel => model('com_content', 'Article');
$id      = (int) ($argv[3] ?? 0);

switch ($argv[2]) {
    case 'setup':
        $categories = model('com_categories', 'Category');
        $blog       = save($categories, ['id' => 0, 'title' => 'Blog', 'alias' => 'blog', 'extension' => 'com_content', 'parent_id' => 1, 'published' => 1, 'language' => '*']);
        $news       = save(model('com_categories', 'Category'), ['id' => 0, 'title' => 'News', 'alias' => 'news', 'extension' => 'com_content', 'parent_id' => $blog, 'published' => 1, 'language' => '*']);
        $hello      = save($article(), ['id' => 0, 'title' => 'Hello', 'alias' => 'hello', 'catid' => $news, 'state' => 1, 'language' => '*', 'articletext' => '<p>Hello</p>']);
        $other      = save($article(), ['id' => 0, 'title' => 'Other', 'alias' => 'other', 'catid' => $blog, 'state' => 1, 'language' => '*', 'articletext' => '<p>Other</p>']);
        echo "$blog $news $hello $other\n";
        break;

    case 'save':
        $item = (array) $article()->getItem($id);
        save($article(), ['id' => $id, 'title' => $item['title'] . ' (edited)', 'alias' => $item['alias'], 'catid' => $item['catid'], 'articletext' => $item['introtext']]);
        break;

    case 'move':
        $item = (array) $article()->getItem($id);
        save($article(), ['id' => $id, 'title' => $item['title'], 'alias' => $argv[5], 'catid' => (int) $argv[4], 'articletext' => $item['introtext']]);
        break;

    case 'publish':
        $pks = [$id];
        $m   = $article();
        check($m->publish($pks, (int) $argv[4]), $m, 'publish');
        break;

    case 'feature':
        $m = $article();
        check($m->featured([$id], 1), $m, 'feature');
        break;

    case 'delete':
        $pks = [$id];
        $m   = $article();
        check($m->delete($pks), $m, 'delete');
        break;

    default:
        fwrite(STDERR, "Unknown action {$argv[2]}\n");
        exit(2);
}
