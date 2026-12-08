# Changelog

## 1.1.0 - 2026-12

- New setting **What to Empty**: *Whole cache* (the default, as in 1.0.0) or *Only the pages of changed articles*.
  In the second, a request that only changes articles (save, delete, state, featured) deletes the pages that show
  them: the article, its categories and tags, the menu items that show them, featured articles, the archive and the
  home pages, before and after the change. The plugin finds them by the cache key that nginx stores in each cache
  file. Anything else still empties the whole cache.
- New settings for that mode: **Extra Pages**, always deleted with an article, and **Article Limit**, above which the
  whole cache is emptied.
- Joomla's own page cache is still emptied whole, and the safety checks of the folder are the same.

## 1.0.0 - 2026-12

First version.

- Empties the nginx page cache folder (fastcgi_cache or proxy_cache) and Joomla's page cache at the end of a
  request that saves, deletes or publishes content, menus, modules, plugins, templates or settings, and on
  System - Clear Cache, `cache:clean` and `core:update`. At most once per request.
- Leaves the cache alone for Scheduled Task runs and for `update:extensions:check`, which change nothing a visitor
  sees.
- Deletes only nginx's own files (32 hex characters, and its temporary files) inside its level folders, never
  follows or removes a symlink, and deletes nothing when the folder is not set, is not its real path, is the site
  root or near it, is not writable, or holds anything nginx does not make. Super Users see a warning in the
  administrator until the folder is right.
- English and Ukrainian.
- Joomla update server.
