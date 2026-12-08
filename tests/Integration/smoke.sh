#!/bin/bash
# Installs the plugin into a fresh Joomla site and checks, with Joomla's own console commands, which jobs empty a
# cache folder filled like nginx fills it, and that wrong folders are never touched.
#
#   tests/Integration/smoke.sh /path/to/joomla dist/plg_system_qrzlitenginxpurge-x.y.z.zip
#
# The site's database is the MariaDB of the CI job (root/root, database joomla, prefix jt_).
set -euo pipefail
site=$(realpath "$1"); zip=$(realpath "$2")
here=$(cd "$(dirname "$0")" && pwd)
work=$(mktemp -d)
cache=$work/nginx
joomla() { php "$site/cli/joomla.php" "$@"; }
db() { mysql -h127.0.0.1 -uroot -proot joomla -N -e "$1"; }
fail() { echo "FAIL: $*" >&2; exit 1; }

# Ten cached pages, levels=1:2, named as nginx names them (md5 of the key)
fill() {
  rm -rf "$cache" && mkdir -p "$cache"
  for k in 0 1 2 3 4 5 6 7 8 9; do
    h=$(printf 'httpsGETexample.com/page%s' "$k" | md5sum | cut -c1-32)
    mkdir -p "$cache/${h:31:1}/${h:29:2}"
    echo "page $k" > "$cache/${h:31:1}/${h:29:2}/$h"
  done
}
count() { find "$1" -type f | wc -l; }
setpath() {
  db "UPDATE jt_extensions SET enabled = 1, params = JSON_OBJECT('path', '$1')
      WHERE type = 'plugin' AND folder = 'system' AND element = 'qrzlitenginxpurge'"
}
# expect <name> keep|empty <command...>: fills the cache, runs the command, counts what is left
expect() {
  local name=$1 want=$2; shift 2
  fill
  local rc=0
  "$@" > "$work/out.txt" 2>&1 || rc=$?
  [ "$rc" = 0 ] || { cat "$work/out.txt"; fail "$name: exit $rc"; }
  local left; left=$(count "$cache")
  if [ "$want" = keep ] && [ "$left" != 10 ]; then fail "$name: the cache must stay, $left of 10 pages left"; fi
  if [ "$want" = empty ] && [ "$left" != 0 ]; then fail "$name: the cache must be emptied, $left pages left"; fi
  echo "ok: $name ($left of 10 pages left)"
}
# untouched <name> <folder> <path setting>: a cache:clean with a wrong folder changes nothing in it
untouched() {
  local name=$1 folder=$2
  setpath "$3"
  # Joomla's own cache folders are emptied by cache:clean itself
  list() { (cd "$folder" && find . -path ./cache -prune -o -path ./administrator/cache -prune -o -print | sort); }
  list > "$work/before.txt"
  local rc=0
  joomla cache:clean -n > "$work/out.txt" 2>&1 || rc=$?
  [ "$rc" = 0 ] || { cat "$work/out.txt"; fail "$name: exit $rc"; }
  list > "$work/after.txt"
  diff "$work/before.txt" "$work/after.txt" || fail "$name: files were deleted"
  echo "ok: $name (nothing deleted)"
}

joomla extension:install --path="$zip" -n | tail -1
joomla extension:list --type=plugin -n | grep -q qrzlitenginxpurge || fail "plugin not installed"
setpath "$cache"

# Routine jobs keep the cache
expect "update:extensions:check" keep joomla update:extensions:check -n
expect "scheduler:run Session GC" keep joomla scheduler:run --id=2 -n
expect "scheduler:run Update Notification" keep joomla scheduler:run --id=3 -n

# Changes empty it
expect "cache:clean" empty joomla cache:clean -n
expect "an article saved" empty php "$here/save-article.php" "$site"
expect "Global Configuration (_system)" empty php "$here/save-article.php" "$site" _system

# Wrong folders: nothing is deleted, and the commands still work
mkdir -p "$site/images/c/62"
key=$(printf 'httpsGETexample.com/' | md5sum | cut -c1-32)
echo x > "$site/images/c/62/$key"
untouched "the site root" "$site" "$site"
untouched "a folder inside the site" "$site/images" "$site/images"
untouched "a folder above the site" "$site" "$(dirname "$site")"
mixed=$work/mixed
mkdir -p "$mixed/b/49" && echo x > "$mixed/b/49/$key" && echo x > "$mixed/notes.txt"
untouched "a folder with other files" "$mixed" "$mixed"
fill
ln -s "$cache" "$work/link"
untouched "a symlink to the cache" "$cache" "$work/link"
untouched "a path with .." "$cache" "$cache/../nginx"
untouched "a relative path" "$cache" "nginx"
untouched "the file system root" "$cache" "/"
untouched "no folder" "$cache" ""
rm -f "$work/link"

# The "articles" mode: a change of articles through Joomla's models deletes only the pages that show them
setmode() {
  db "UPDATE jt_extensions SET enabled = 1, params = JSON_OBJECT('path', '$cache', 'mode', '$1', 'pages', '/latest')
      WHERE type = 'plugin' AND folder = 'system' AND element = 'qrzlitenginxpurge'"
}
PAGES='/ /en/ /latest /blog /blog?start=10 /blog/news /blog/news.feed?type=rss /blog/news/hello /blog/news/hello.html
/blog/news/hi /blog/other /contacts /sport /component/content/article/other?catid=8'
# Cache files as nginx writes them: a binary header, the key, the response
pages() {
  rm -rf "$cache" && mkdir -p "$cache"
  for p in $PAGES; do
    local key="httpsGETexample.com$p" h
    h=$(printf '%s' "$key" | md5sum | cut -c1-32)
    mkdir -p "$cache/${h:31:1}/${h:29:2}"
    printf '\005\000\000\000header\n\nKEY: %s\nHTTP/1.1 200 OK\r\n\r\npage' "$key" > "$cache/${h:31:1}/${h:29:2}/$h"
  done
}
left() {
  local out=() p h
  for p in $PAGES; do
    h=$(printf '%s' "httpsGETexample.com$p" | md5sum | cut -c1-32)
    [ -f "$cache/${h:31:1}/${h:29:2}/$h" ] && out+=("$p")
  done
  echo "${out[*]}"
}
# change <name> "<pages left>" <articles.php action...>
change() {
  local name=$1 want=$2; shift 2
  pages
  php "$here/articles.php" "$site" "$@" > "$work/out.txt" 2>&1 || { cat "$work/out.txt"; fail "$name: exit"; }
  local got; got=$(left)
  [ "$got" = "$want" ] || { cat "$work/out.txt"; fail "$name: pages left: '$got', expected '$want'"; }
  echo "ok: $name (left: $got)"
}

ids=$(php "$here/articles.php" "$site" setup) || { echo "$ids"; fail "setup"; }
read -r blog news hello other <<< "$ids"
echo "categories: blog $blog, news $news; articles: hello $hello, other $other"
setmode articles
change "articles mode: an article saved" "/blog/news/hi /blog/other /contacts /sport /component/content/article/other?catid=8" save "$hello"
change "articles mode: moved and renamed" "/blog/other /contacts /sport /component/content/article/other?catid=8" move "$hello" "$blog" hi
change "articles mode: unpublished" "/blog/news /blog/news.feed?type=rss /blog/news/hello /blog/news/hello.html /blog/news/hi /contacts /sport" publish "$other" 0
change "articles mode: featured" "/blog/news /blog/news.feed?type=rss /blog/news/hello /blog/news/hello.html /blog/other /contacts /sport /component/content/article/other?catid=8" feature "$hello"
change "articles mode: trashed" "/blog/news /blog/news.feed?type=rss /blog/news/hello /blog/news/hello.html /blog/news/hi /contacts /sport" publish "$other" -2
change "articles mode: deleted" "/blog/news /blog/news.feed?type=rss /blog/news/hello /blog/news/hello.html /blog/news/hi /contacts /sport" delete "$other"

# The routine jobs and the other changes in the "articles" mode
expect "articles mode: update:extensions:check" keep joomla update:extensions:check -n
expect "articles mode: scheduler:run Session GC" keep joomla scheduler:run --id=2 -n
expect "articles mode: cache:clean" empty joomla cache:clean -n
expect "articles mode: Global Configuration (_system)" empty php "$here/save-article.php" "$site" _system
setmode full
change "full mode: an article saved" "" save "$hello"
echo "All checks passed"
