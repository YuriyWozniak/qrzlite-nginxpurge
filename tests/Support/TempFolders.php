<?php

namespace QrzLite\Tests\Support;

/**
 * Temporary folders for a test, removed after it (symlinks are removed, never followed).
 */
trait TempFolders
{
    private string $temp = '';

    protected function tempFolder(): string
    {
        if ($this->temp === '') {
            $base       = (string) realpath(sys_get_temp_dir());
            $this->temp = str_replace('\\', '/', $base) . '/qrzlite-nginxpurge-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->temp, 0777, true);
        }

        return $this->temp;
    }

    /**
     * Creates files (with their folders) under a folder. Returns the folder.
     *
     * @param  list<string>  $files  Relative paths
     */
    protected function makeFiles(string $folder, array $files): string
    {
        foreach ($files as $file) {
            $path = $folder . '/' . $file;

            if (!is_dir(\dirname($path))) {
                mkdir(\dirname($path), 0777, true);
            }

            file_put_contents($path, 'x');
        }

        return $folder;
    }

    /**
     * Creates a symlink, or skips the test where the system does not allow one (Windows without the right).
     */
    protected function symlinkOrSkip(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            $this->markTestSkipped('Symlinks cannot be created here');
        }
    }

    /**
     * Files under a folder, relative paths sorted; symlinks are listed, not followed.
     *
     * @return list<string>
     */
    protected function filesIn(string $folder): array
    {
        $list = [];
        $walk = static function (string $dir, string $prefix) use (&$walk, &$list): void {
            foreach (scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $path = $dir . '/' . $name;

                if (is_dir($path) && !is_link($path)) {
                    $walk($path, $prefix . $name . '/');
                } else {
                    $list[] = $prefix . $name;
                }
            }
        };
        $walk($folder, '');
        sort($list);

        return $list;
    }

    protected function tearDown(): void
    {
        if ($this->temp !== '' && is_dir($this->temp)) {
            self::remove($this->temp);
        }

        $this->temp = '';
        parent::tearDown();
    }

    private static function remove(string $path): void
    {
        if (is_link($path)) {
            // A link to a folder is removed with rmdir on Windows, with unlink elsewhere.
            @unlink($path) || @rmdir($path);

            return;
        }

        if (is_dir($path)) {
            @chmod($path, 0777);

            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::remove($path . '/' . $name);
                }
            }

            rmdir($path);

            return;
        }

        unlink($path);
    }
}
