<?php

namespace QrzLite\Tests\Unit;

use PHPUnit\Framework\TestCase;
use QrzLite\Plugin\System\NginxPurge\Cache\Problem;

/**
 * The manifest, the language files, the changelog and the update server file agree.
 */
final class PackageTest extends TestCase
{
    private const LANGUAGES = ['en-GB', 'uk-UA'];

    private static function manifest(): \SimpleXMLElement
    {
        $xml = simplexml_load_file(SRC_PATH . '/qrzlitenginxpurge.xml');
        self::assertNotFalse($xml);

        return $xml;
    }

    /**
     * @return array<string, string>
     */
    private static function strings(string $language, string $file): array
    {
        $strings = parse_ini_file(SRC_PATH . '/language/' . $language . '/' . $file, false, INI_SCANNER_RAW);
        self::assertIsArray($strings, $language . '/' . $file);

        return array_map('strval', $strings);
    }

    public function testManifest(): void
    {
        $xml = self::manifest();

        $this->assertSame('plugin', (string) $xml['type']);
        $this->assertSame('system', (string) $xml['group']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $xml->version);
        $this->assertSame('QrzLite\Plugin\System\NginxPurge', (string) $xml->namespace);
        $this->assertSame('qrzlitenginxpurge', (string) $xml->files->folder[0]['plugin']);
        $this->assertSame('', (string) ($xml->xpath('//field[@name="path"]')[0]['default'] ?? ''), 'The folder has no default');

        foreach ($xml->files->folder as $folder) {
            $this->assertDirectoryExists(SRC_PATH . '/' . $folder);
        }
    }

    public function testEveryLanguageHasEveryString(): void
    {
        $xml  = (string) file_get_contents(SRC_PATH . '/qrzlitenginxpurge.xml');
        $code = (string) file_get_contents(SRC_PATH . '/src/Extension/NginxPurge.php');
        $used = [];
        preg_match_all('/PLG_SYSTEM_QRZLITENGINXPURGE_[A-Z_]+/', $xml . $code, $found);

        foreach ($found[0] as $key) {
            if (!str_ends_with($key, '_PROBLEM_')) {
                $used[] = $key;
            }
        }

        foreach ((new \ReflectionClass(Problem::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC) as $problem) {
            $used[] = 'PLG_SYSTEM_QRZLITENGINXPURGE_PROBLEM_' . $problem;
        }

        $english = self::strings('en-GB', 'plg_system_qrzlitenginxpurge.ini');

        foreach (array_unique($used) as $key) {
            $this->assertArrayHasKey($key, $english);
        }

        foreach (self::LANGUAGES as $language) {
            foreach (['plg_system_qrzlitenginxpurge.ini', 'plg_system_qrzlitenginxpurge.sys.ini'] as $file) {
                $this->assertSame(array_keys(self::strings('en-GB', $file)), array_keys(self::strings($language, $file)), "$language/$file");
            }

            $this->assertSame(
                self::strings($language, 'plg_system_qrzlitenginxpurge.sys.ini'),
                array_intersect_key(self::strings($language, 'plg_system_qrzlitenginxpurge.ini'), self::strings($language, 'plg_system_qrzlitenginxpurge.sys.ini')),
                "$language: the .sys.ini strings are the same in the .ini"
            );
        }
    }

    public function testTheChangelogHasThisVersion(): void
    {
        $changelog = (string) file_get_contents(\dirname(SRC_PATH) . '/CHANGELOG.md');

        $this->assertStringContainsString("\n## " . self::manifest()->version . ' - ', $changelog);
    }

    public function testTheUpdateServerFile(): void
    {
        $file = \dirname(SRC_PATH) . '/updates.xml';

        if (!is_file($file)) {
            $this->markTestSkipped('No updates.xml before the first release');
        }

        $xml = simplexml_load_file($file);
        $this->assertNotFalse($xml);
        $update = $xml->update;

        $this->assertSame('qrzlitenginxpurge', (string) $update->element);
        $this->assertSame('plugin', (string) $update->type);
        $this->assertSame('system', (string) $update->folder);
        $this->assertSame(
            'https://raw.githubusercontent.com/YuriyWozniak/qrzlite-nginxpurge/main/updates.xml',
            (string) self::manifest()->updateservers->server
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $update->sha256);
        $this->assertStringEndsWith('/v' . $update->version . '/plg_system_qrzlitenginxpurge-' . $update->version . '.zip', (string) $update->downloads->downloadurl);
        $this->assertTrue(version_compare((string) $update->version, (string) self::manifest()->version, '<='));
    }
}
