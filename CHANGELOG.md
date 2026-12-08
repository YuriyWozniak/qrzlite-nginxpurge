# Changelog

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
