# QrzLite nginx Cache Purge

A Joomla 5 and 6 system plugin that empties the nginx page cache (`fastcgi_cache` or `proxy_cache`) when the
site changes, so edits show at once while visitors get pages straight from nginx.

- **When.** Saving, deleting, publishing or unpublishing content, categories, menus, modules, plugins, templates and
  settings; *System → Clear Cache*; the console commands `cache:clean` and `core:update`. The cache is emptied at most
  once per request, at its end, after the change is saved. Joomla's own page cache (*System - Page Cache*) is emptied
  with it.
- **Not when.** Scheduled Task runs and the console command `update:extensions:check`, which change nothing a visitor
  sees. Joomla still sends save and cache events for them (the task log row, the `_system` cache group), and
  emptying the cache on those emptied it several times a day.
- **The whole cache, or only the pages of changed articles.** By default the whole cache: almost any edit changes
  menus, category lists, modules or search too. A site that edits articles often can choose to delete only their
  pages (see [Only the pages of changed articles](#only-the-pages-of-changed-articles)).
- **Safe by design.** A wrong path deletes nothing. See [Safety](#safety).

No cache warming, no `ngx_cache_purge` module: the plugin deletes nginx's files itself.

## Requirements

- Joomla 5.x or 6.x, PHP 8.1 or later (Joomla 6: PHP 8.3).
- nginx with a cache path that has `levels` (e.g. `levels=1:2`).
- PHP running on the same server as nginx, allowed to delete nginx's cache files (see [Permissions](#permissions)).

## Installation

1. Download `plg_system_qrzlitenginxpurge-<version>.zip` from the
   [releases](https://github.com/YuriyWozniak/qrzlite-nginxpurge/releases) and install it in *System → Install →
   Extensions*, or with `php cli/joomla.php extension:install --path=<zip>`.
2. Open *System → Plugins → System - QrzLite nginx Cache Purge*, set **nginx Cache Folder** to the folder of your
   `fastcgi_cache_path` (e.g. `/var/cache/nginx/example`), and enable the plugin.

The folder has no default. Until it is set and usable, the plugin does nothing on the site, and Super Users see a
warning in the administrator that says what is wrong.

## Only the pages of changed articles

**What to Empty** in the plugin's settings is *Whole cache* by default. With *Only the pages of changed articles*,
a request that only saves, deletes, publishes, unpublishes, archives, trashes or features articles deletes only:

- the article's page, wherever it is shown: under any menu item, in any language, with any query string (print
  view, pagination of a long article);
- the pages of its category and of the categories above it, with their pagination and feeds;
- the pages of its tags;
- the menu items that show the article, its categories or tags, featured articles or the archive;
- the home page of each language;
- the **Extra Pages** of the settings, one path per line: `/news` for that page (with its pagination and feeds),
  `/news/*` for it and every page below it. List the pages whose modules show articles, such as latest news.

What the article was before the change counts too: moved to another category, renamed or untagged, its old pages go
as well. Anything else in the same request (a category, a menu, a module, settings, *Clear Cache*), more articles in
one action than **Article Limit** (50 by default), or an error on the way, empties the whole cache as before.
Joomla's own page cache is always emptied whole.

How it finds the pages: nginx writes the cache key at the start of each cache file (`KEY: ...`). The plugin reads
it, takes the URL path from it (the part from the first `/` after the host), and compares the path's segments with
the aliases of the article, its categories and tags (`hello` or `5-hello`; a suffix such as `.html` and the query
string do not count) and with the paths of the menu items. So it works with any router setting, language prefix and
`levels`, and the same from the administrator, the site and the console. Your `fastcgi_cache_key` must therefore
contain the request URI right after the host, as `$scheme$request_method$host$request_uri` does; nothing may follow
it. Without search engine friendly URLs every page is `/index.php?...`, which counts as a home page, so every page is
deleted.

The trade-off: other pages that show the article, such as a module of latest articles on a page that is not in the
list, keep the old content until nginx's cache time (`fastcgi_cache_valid`) ends. When that matters for a site,
list those pages, or keep *Whole cache*.

Updates show in *System → Update → Extensions* and in `update:extensions:check`, like any other extension.

## Safety

The plugin checks the folder before every purge and deletes nothing at all if:

- no folder is set, or the path is not absolute;
- the folder does not exist, is not a folder, or is outside `open_basedir`;
- the path is not the folder's real path: a symlink anywhere in it, `.`, `..` or `//`. The warning names the real
  path; the plugin never follows the link;
- the folder is the file system root, the Joomla site root, a folder above it or a folder inside it;
- PHP cannot write to it;
- its top level holds anything but nginx's level folders (1 or 2 lowercase hex characters): a single other file or
  folder means the path points somewhere else.

In a folder that passes, it deletes only files that nginx names (in the articles mode, only cache files whose key
matches a changed page, or that have no key; never a temporary file): 32 hex characters (the MD5 of the cache key), and
nginx's temporary files (10 digits, or the key, a dot and 10 digits). It never follows or removes a symlink, enters
only level folders, goes no deeper than nginx's 3 levels, and removes no folders. Anything else in the folder stays.

The unit tests try all of this with wrong paths, a site root, symlinks and mixed folders; the CI also installs the
plugin in real Joomla 5 and 6 sites and checks which console commands empty a cache folder.

## nginx configuration

A sample for PHP-FPM with `fastcgi_cache`; `proxy_cache` works the same way. Adjust the names and times.

```nginx
# http {} block: one zone per site
fastcgi_cache_path /var/cache/nginx/example levels=1:2 keys_zone=example:10m max_size=256m inactive=60d
                   use_temp_path=off;

server {
    server_name example.com;
    root /var/www/example.com;

    # Requests that must never come from the cache (see below)
    set $no_cache 0;
    if ($request_method !~ ^(GET|HEAD)$)               { set $no_cache 1; }
    if ($http_cookie ~* "joomla_user_state=logged_in") { set $no_cache 1; }
    if ($arg_task != "")                                { set $no_cache 1; }
    if ($arg_format ~* "^(json|raw)$")                  { set $no_cache 1; }
    if ($arg_option ~* "^com_(users|ajax|config|privacy|media|contact|finder|search)") { set $no_cache 1; }
    if ($request_uri ~* "^/([a-z][a-z]/)?(search|component|contact)(\.html|/|\?|$)")   { set $no_cache 1; }

    location / {
        try_files $uri $uri/ /index.php?$args;
    }

    # Front-end pages: every SEF URL ends here
    location = /index.php {
        error_page 418 = @no_cache;
        if ($no_cache) { return 418; }

        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.4-fpm-example.sock;

        fastcgi_cache          example;
        fastcgi_cache_key      "$scheme$request_method$host$request_uri";
        fastcgi_cache_valid    200 301 30d;
        fastcgi_cache_valid    404 10m;
        # Joomla sends no-cache headers and a guest session cookie with every page:
        # cache it anyway, and never store or send that cookie with a cached page.
        fastcgi_ignore_headers Cache-Control Expires Set-Cookie;
        fastcgi_hide_header    Set-Cookie;
        fastcgi_cache_use_stale error timeout updating http_500 http_503;
        fastcgi_cache_background_update on;
        fastcgi_cache_lock     on;
        add_header X-Cache $upstream_cache_status;
    }

    # Everything personal goes straight to PHP, with its cookies
    location @no_cache {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.4-fpm-example.sock;
    }

    # The administrator and other PHP files are never cached
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.4-fpm-example.sock;
    }
}
```

### What must not be cached

A cached page is the same for every visitor, so nothing personal may be cached:

- **Logged-in users.** Joomla sets the cookie `joomla_user_state=logged_in` on login to the site (the *User -
  Joomla!* plugin) and removes it on logout: requests with it bypass the cache.
- **POST and other non-GET requests**: form submissions, logins, votes.
- **Pages with a form.** A form carries a token tied to the visitor's session; a cached copy would carry the first
  visitor's token, and the form would fail for everyone else. Contact forms, login, registration and profile pages
  (`com_contact`, `com_users`), and any form of your own: add its URLs to the `$no_cache` rules.
- **Tasks, AJAX and raw output**: `task=`, `com_ajax`, `format=json|raw` (the lazy scheduler uses these).
- **Search**: `?q=`, `?searchword=`, `/search`. Every query would be a new cache entry.
- **The administrator** (`/administrator/`) and the API (`/api/`): they do not go through `location = /index.php`.

On a multilingual site the language must be in the URL only (*System - Language Filter*: no browser detection, no
language cookie), or the cache key needs the cookie or `Accept-Language` too.

## Permissions

nginx creates the cache folders with mode `0700` and the files with `0600`, as its worker user (usually
`www-data` or `nginx`). Deleting a file needs write permission on its folder, so **the PHP-FPM pool must run as
nginx's user**:

```ini
; /etc/php/8.4/fpm/pool.d/example.conf
user = www-data
group = www-data
```

A pool with a user of its own cannot delete them: nginx has no setting for the mode of its cache folders, and the
`0700` it creates them with also masks out the group entries of a default ACL. Check it as the pool's user:

```sh
sudo -u www-data find /var/cache/nginx/example -type f -name '????????????????????????????????' -delete
```

The plugin's warning in the administrator says when PHP cannot write to the cache folder itself; files in level
folders it cannot write are left, and PHP's error log says so.

### open_basedir

If the PHP pool has an `open_basedir`, add the cache folder to it, or PHP cannot see the folder and the plugin
reports it as missing:

```ini
; /etc/php/8.4/fpm/pool.d/example.conf
php_admin_value[open_basedir] = /var/www/example.com:/tmp:/var/cache/nginx/example
```

The console commands (`cli/joomla.php`) run under the CLI's `php.ini`, not the pool's, and as the user who runs
them: run them as the pool's user (`sudo -u www-data php cli/joomla.php cache:clean`) so they can empty the cache
too.

## Development

```sh
composer install
composer joomla      # fetch the Joomla libraries the tests load (.cache/joomla)
composer lint        # PHP syntax, code style, PHPStan against Joomla 5.4 and 6.2
composer test        # unit tests
composer build       # dist/plg_system_qrzlitenginxpurge-<version>.zip
```

`JOOMLA_VERSION=6.2.1 composer test` picks the Joomla version. The symlink tests run where PHP may create symlinks
(Linux, macOS; skipped on Windows without that right). `tests/Integration/smoke.sh` installs the plugin in a real
Joomla site and runs the console commands; the CI runs it against Joomla 5.4 and 6.2.

### Releases

1. Raise the version in `src/qrzlitenginxpurge.xml` and add it to `CHANGELOG.md`.
2. Tag `main` as `vX.Y.Z` and push the tag: the CI builds the zip and publishes the release.
3. Download the release's zip, run `php build/updates.php plg_system_qrzlitenginxpurge-X.Y.Z.zip` and commit
   `updates.xml`. Sites see the new version from then on.

## License

GNU General Public License version 2 or later; see [LICENSE](LICENSE).
