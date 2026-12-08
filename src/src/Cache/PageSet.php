<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Cache;

/**
 * The cached pages a targeted purge deletes, matched against the cache key that nginx stores in each cache file.
 *
 * Only the path of the key's URL counts: the host, the query string (pagination, feeds, print) and a file suffix
 * (".html", ".feed") do not, and a leading "index.php" is dropped. A page matches when its path:
 * - is a home page: no path at all, or only a language code ("/", "/en", "/index.php?..."; so every page of a
 *   site without search engine friendly URLs matches);
 * - ends with one of the names (the last segment: an article's, category's or tag's alias, or "id-alias");
 * - ends with one of the menu paths ("company/about", whatever language code comes before it);
 * - is one of the extra paths, or, for an extra path that ends with "*", starts with it.
 *
 * A key without a path, or a file without a key, matches: when in doubt, a page is deleted.
 */
final class PageSet
{
    /** @var array<string, true> */
    private array $names = [];

    /** @var list<list<string>> */
    private array $menuPaths = [];

    /** @var array<string, true> */
    private array $languages = [];

    /** @var list<array{list<string>, bool}> Segments, and whether pages below them match too */
    private array $extra = [];

    /**
     * @param  list<string>  $names      Last path segments
     * @param  list<string>  $menuPaths  Menu item paths, "company/about"
     * @param  list<string>  $languages  URL language codes, "en"
     * @param  list<string>  $extra      Paths, one per entry, "/news" or "/news/*"; empty entries and "#..." are skipped
     */
    public function __construct(array $names, array $menuPaths = [], array $languages = [], array $extra = [])
    {
        foreach ($names as $name) {
            $name = self::lower(trim($name));

            if ($name !== '') {
                $this->names[$name] = true;
            }
        }

        foreach ($menuPaths as $path) {
            $segments = self::segments($path);

            if ($segments !== []) {
                $this->menuPaths[] = $segments;
            }
        }

        foreach ($languages as $code) {
            $code = self::lower(trim($code));

            if ($code !== '') {
                $this->languages[$code] = true;
            }
        }

        foreach ($extra as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_contains($line, '://')) {
                $line = self::uri($line) ?? '/';
            }

            $below = str_ends_with($line, '*');

            $this->extra[] = [self::segments(rtrim($line, '*')), $below];
        }
    }

    /**
     * Whether the page of a cache key must be deleted.
     *
     * @param  string|null  $key  The key from the cache file ("httpsGETexample.com/en/news?start=10"), null if unknown
     */
    public function matches(?string $key): bool
    {
        $uri = $key === null ? null : self::uri($key);

        if ($uri === null) {
            return true;
        }

        $segments = self::segments($uri);
        $count    = \count($segments);

        if ($count === 0 || ($count === 1 && isset($this->languages[$segments[0]]))) {
            return true;
        }

        if (isset($this->names[$segments[$count - 1]])) {
            return true;
        }

        foreach ($this->menuPaths as $path) {
            if ($count >= \count($path) && \array_slice($segments, -\count($path)) === $path) {
                return true;
            }
        }

        foreach ($this->extra as [$path, $below]) {
            if ($below ? \array_slice($segments, 0, \count($path)) === $path : $segments === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * The URL path and query of a cache key, from its first "/" that is not part of "://"; null without one.
     */
    public static function uri(string $key): ?string
    {
        $slash = strpos($key, '/');

        if ($slash !== false && $slash > 0 && $key[$slash - 1] === ':' && substr($key, $slash, 2) === '//') {
            $slash = strpos($key, '/', $slash + 2);
        }

        return $slash === false ? null : substr($key, $slash);
    }

    /**
     * The lowercase, decoded segments of a URL path, without query string, a leading "index.php" and the file
     * suffix of the last segment.
     *
     * @return  list<string>
     */
    public static function segments(string $uri): array
    {
        $path     = (string) preg_replace('/[?#].*$/sD', '', $uri);
        $segments = [];

        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment !== '' && $segment !== '.') {
                $segments[] = self::lower($segment);
            }
        }

        if ($segments !== [] && $segments[0] === 'index.php') {
            array_shift($segments);
        }

        $last = \count($segments) - 1;

        if ($last >= 0) {
            $segments[$last] = (string) preg_replace('/\.[a-z0-9]{1,10}$/D', '', $segments[$last]);

            if ($segments[$last] === '') {
                array_pop($segments);
            }
        }

        return $segments;
    }

    private static function lower(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
    }
}
