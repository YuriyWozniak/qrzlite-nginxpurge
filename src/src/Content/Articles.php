<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Content;

use Joomla\Database\DatabaseDriver;
use QrzLite\Plugin\System\NginxPurge\Cache\PageSet;

/**
 * The articles a request changed, and the pages that show them.
 *
 * The pages are found by the names in their URLs, not by Joomla's router, so that they are the same in the
 * administrator, on the site and in the console, in every language: an article's page ends with its alias (or
 * "id-alias"), a category's page with the alias of the category or of the menu item that shows it. That covers:
 * - the article's own page, wherever it is shown;
 * - the pages of its category and of the categories above it, the menu items that show them, with pagination and
 *   feeds;
 * - the pages of its tags, and the menu items that show them;
 * - the menu items that show the article itself, featured articles or the archive;
 * - the home page of each language.
 *
 * What an article was before a change counts too (remember() before a save or a delete): moved to another category,
 * renamed or untagged, the old pages are deleted as well.
 */
final class Articles
{
    /** @var array<int, true> */
    private array $ids = [];

    /** @var array<string, true> */
    private array $names = [];

    /** @var array<int, true> */
    private array $categories = [];

    /** @var array<int, true> */
    private array $tags = [];

    public function __construct(private readonly DatabaseDriver $db)
    {
    }

    /**
     * An article changed: its pages are found when the request ends, from what it is then.
     */
    public function add(int $id): void
    {
        $this->ids[$id] = true;
    }

    /**
     * An article is about to change: its pages are found now, from what it is before the change.
     */
    public function remember(int $id): void
    {
        $this->load([$id]);
    }

    /**
     * How many articles changed.
     */
    public function count(): int
    {
        return \count($this->ids);
    }

    /**
     * The pages to delete: those of the changed articles, and the extra paths.
     *
     * @param  list<string>  $extra  Paths that are always deleted ("/news", "/news/*")
     */
    public function pages(array $extra = []): PageSet
    {
        $this->load(array_keys($this->ids));

        $paths = [];

        foreach ($this->ancestors(array_keys($this->categories)) as $category) {
            $this->name((int) $category->id, (string) $category->alias);
            $this->categories[(int) $category->id] = true;
        }

        foreach ($this->menuItems() as $item) {
            if ($this->shows((string) $item->link)) {
                $paths[] = (string) $item->path;
            }
        }

        return new PageSet(array_keys($this->names), $paths, $this->languages(), $extra);
    }

    /**
     * @param  list<int>  $ids
     */
    private function load(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'alias', 'catid']))
            ->from($this->db->quoteName('#__content'))
            ->whereIn($this->db->quoteName('id'), $ids);

        foreach ($this->db->setQuery($query)->loadObjectList() as $article) {
            $this->name((int) $article->id, (string) $article->alias);
            $this->categories[(int) $article->catid] = true;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['t.id', 't.alias']))
            ->from($this->db->quoteName('#__contentitem_tag_map', 'm'))
            ->join('INNER', $this->db->quoteName('#__tags', 't'), $this->db->quoteName('t.id') . ' = ' . $this->db->quoteName('m.tag_id'))
            ->where($this->db->quoteName('m.type_alias') . ' = ' . $this->db->quote('com_content.article'))
            ->whereIn($this->db->quoteName('m.content_item_id'), $ids);

        foreach ($this->db->setQuery($query)->loadObjectList() as $tag) {
            $this->name((int) $tag->id, (string) $tag->alias);
            $this->tags[(int) $tag->id] = true;
        }
    }

    /**
     * The categories and the categories above them, without the root.
     *
     * @param  list<int>  $ids
     *
     * @return  list<object{id: int|string, alias: string}>
     */
    private function ancestors(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['p.id', 'p.alias']))
            ->from($this->db->quoteName('#__categories', 'c'))
            ->join(
                'INNER',
                $this->db->quoteName('#__categories', 'p'),
                $this->db->quoteName('p.lft') . ' <= ' . $this->db->quoteName('c.lft')
                    . ' AND ' . $this->db->quoteName('p.rgt') . ' >= ' . $this->db->quoteName('c.rgt')
            )
            ->whereIn($this->db->quoteName('c.id'), $ids)
            ->where($this->db->quoteName('p.level') . ' > 0')
            ->where($this->db->quoteName('p.extension') . ' = ' . $this->db->quote('com_content'));

        /** @var list<object{id: int|string, alias: string}> */
        return $this->db->setQuery($query)->loadObjectList();
    }

    /**
     * The site's menu items of articles and tags.
     *
     * @return  list<object{path: string, link: string}>
     */
    private function menuItems(): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['path', 'link']))
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('client_id') . ' = 0')
            ->where($this->db->quoteName('home') . ' = 0')
            ->where('(' . $this->db->quoteName('link') . ' LIKE ' . $this->db->quote('index.php?option=com_content&%')
                . ' OR ' . $this->db->quoteName('link') . ' LIKE ' . $this->db->quote('index.php?option=com_tags&%') . ')');

        /** @var list<object{path: string, link: string}> */
        return $this->db->setQuery($query)->loadObjectList();
    }

    /**
     * The codes of the site languages in URLs ("en").
     *
     * @return  list<string>
     */
    private function languages(): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('sef'))
            ->from($this->db->quoteName('#__languages'));

        return array_map('strval', $this->db->setQuery($query)->loadColumn());
    }

    /**
     * Whether a menu item shows one of the changed articles, their categories or tags, featured articles or the
     * archive.
     */
    private function shows(string $link): bool
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        $view = $query['view'] ?? '';
        $ids  = array_map('intval', (array) ($query['id'] ?? []));

        return match ($query['option'] ?? '') {
            'com_content' => match ($view) {
                'article'             => array_intersect_key(array_flip($ids), $this->ids) !== [],
                'category'            => array_intersect_key(array_flip($ids), $this->categories) !== [],
                'featured', 'archive' => true,
                default               => false,
            },
            'com_tags' => $view === 'tag' && array_intersect_key(array_flip($ids), $this->tags) !== [],
            default    => false,
        };
    }

    private function name(int $id, string $alias): void
    {
        if ($alias !== '') {
            $this->names[$alias]             = true;
            $this->names[$id . '-' . $alias] = true;
        }
    }
}
