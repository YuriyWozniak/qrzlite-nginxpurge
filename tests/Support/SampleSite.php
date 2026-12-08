<?php

namespace QrzLite\Tests\Support;

use Joomla\Database\Sqlite\SqliteDriver;

/**
 * The tables of a small Joomla site, in an SQLite database in memory: what Content\Articles reads.
 *
 * Categories: Blog (8) with News (9) and Events (11) inside it, Other (10).
 * Articles: Hello (5) in News, tagged Sport (3); Other article (6) in Other, tagged Music (4); Moved (7) in Other.
 * Menu items: Blog (category 8), company/about (article 5), contacts (article 6), featured, archive, sport-tag
 * (tag 3), music-tag (tag 4), other-cat (category 10), a contact form, and the home page.
 * Languages: en, uk.
 */
final class SampleSite
{
    public static function database(): SqliteDriver
    {
        $db = new SqliteDriver(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'jt_']);

        foreach ([
            'CREATE TABLE jt_content (id INTEGER PRIMARY KEY, alias TEXT, catid INTEGER)',
            'CREATE TABLE jt_categories (id INTEGER PRIMARY KEY, alias TEXT, lft INTEGER, rgt INTEGER, level INTEGER, extension TEXT)',
            'CREATE TABLE jt_tags (id INTEGER PRIMARY KEY, alias TEXT)',
            'CREATE TABLE jt_contentitem_tag_map (type_alias TEXT, content_item_id INTEGER, tag_id INTEGER)',
            'CREATE TABLE jt_menu (id INTEGER PRIMARY KEY, path TEXT, link TEXT, client_id INTEGER, home INTEGER)',
            'CREATE TABLE jt_languages (lang_id INTEGER PRIMARY KEY, sef TEXT)',
            "INSERT INTO jt_categories VALUES (1, 'root', 0, 13, 0, 'system'), (8, 'blog', 1, 6, 1, 'com_content'),
                (9, 'news', 2, 3, 2, 'com_content'), (11, 'events', 4, 5, 2, 'com_content'), (10, 'other', 7, 8, 1, 'com_content'),
                (12, 'uncategorised', 9, 10, 1, 'com_contact')",
            "INSERT INTO jt_content VALUES (5, 'hello', 9), (6, 'other-article', 10), (7, 'moved', 10)",
            "INSERT INTO jt_tags VALUES (1, 'root'), (3, 'sport'), (4, 'music')",
            "INSERT INTO jt_contentitem_tag_map VALUES ('com_content.article', 5, 3), ('com_content.article', 6, 4),
                ('com_contact.contact', 5, 4)",
            "INSERT INTO jt_menu VALUES
                (101, 'home', 'index.php?option=com_content&view=featured', 0, 1),
                (102, 'blog', 'index.php?option=com_content&view=category&layout=blog&id=8', 0, 0),
                (103, 'company/about', 'index.php?option=com_content&view=article&id=5', 0, 0),
                (104, 'contacts', 'index.php?option=com_content&view=article&id=6', 0, 0),
                (105, 'featured', 'index.php?option=com_content&view=featured', 0, 0),
                (106, 'archive', 'index.php?option=com_content&view=archive', 0, 0),
                (107, 'sport-tag', 'index.php?option=com_tags&view=tag&id[0]=3', 0, 0),
                (108, 'music-tag', 'index.php?option=com_tags&view=tag&id[0]=4', 0, 0),
                (109, 'other-cat', 'index.php?option=com_content&view=category&id=10', 0, 0),
                (110, 'write-to-us', 'index.php?option=com_contact&view=contact&id=5', 0, 0),
                (111, 'all-tags', 'index.php?option=com_tags&view=tags', 0, 0),
                (112, 'categories', 'index.php?option=com_content&view=categories&id=0', 0, 0),
                (113, 'admin-article', 'index.php?option=com_content&view=article&id=5', 1, 0)",
            "INSERT INTO jt_languages VALUES (1, 'en'), (2, 'uk')",
        ] as $sql) {
            $db->setQuery($sql)->execute();
        }

        return $db;
    }
}
