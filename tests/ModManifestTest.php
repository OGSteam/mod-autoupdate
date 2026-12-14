<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/ModManifest.php';
require_once __DIR__ . '/../core/UpdateFilesystem.php';

final class ModManifestTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/autoupdate-manifest-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/example', 0700, true);
        file_put_contents($this->directory . '/example/example.php', '<?php');
    }

    protected function tearDown(): void
    {
        autoupdateRemoveTree($this->directory);
    }

    private function legacyManifest(): void
    {
        file_put_contents($this->directory . '/example/version.txt', "example\n1.2.0\nexample,Example,example,example,example.php,1,0\n4.0.0\n");
    }

    private function composerManifest(?array $ogspy, ?string $version = '2.0.0'): void
    {
        $composer = ['name' => 'ogsteam/mod-example', 'extra' => $ogspy === null ? [] : ['ogspy' => $ogspy]];
        if ($version !== null) {
            $composer['version'] = $version;
        }
        file_put_contents($this->directory . '/example/composer.json', json_encode($composer, JSON_THROW_ON_ERROR));
    }

    private function ogspyMetadata(): array
    {
        return [
            'title' => 'example', 'menu' => 'Example', 'action' => 'example',
            'root' => 'example', 'link' => 'example.php', 'active' => true,
            'admin_only' => false, 'requires_ogspy' => '4.1.0',
        ];
    }

    public function testComposerMetadataSuppliesModVersionAndRequirements(): void
    {
        $this->composerManifest($this->ogspyMetadata());

        $manifest = autoupdateLoadModManifest($this->directory . '/example');
        self::assertSame('2.0.0', $manifest['version']);
        self::assertSame('4.1.0', $manifest['requires_ogspy']);
        self::assertSame(1, $manifest['active']);
        self::assertSame(0, $manifest['admin_only']);
    }

    public function testComposerWithoutOgspyMetadataIsRejected(): void
    {
        $this->composerManifest(null);

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example');
    }

    public function testComposerWithoutTopLevelVersionIsRejected(): void
    {
        $this->composerManifest($this->ogspyMetadata(), null);

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example');
    }

    public function testNestedVersionIsRejected(): void
    {
        $metadata = $this->ogspyMetadata();
        $metadata['version'] = '2.0.0';
        $this->composerManifest($metadata);

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example');
    }

    public function testComposerAcceptsNumericStringFlags(): void
    {
        $metadata = $this->ogspyMetadata();
        $metadata['active'] = '1';
        $metadata['admin_only'] = '0';
        $this->composerManifest($metadata);

        $manifest = autoupdateLoadModManifest($this->directory . '/example');
        self::assertSame(1, $manifest['active']);
        self::assertSame(0, $manifest['admin_only']);
    }

    public function testBothManifestFormatsAreRejected(): void
    {
        $this->legacyManifest();
        $this->composerManifest($this->ogspyMetadata());

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example');
    }

    public function testLegacyManifestOnlyNeedsMinimumOgspyVersionForAutoUpdate(): void
    {
        file_put_contents($this->directory . '/example/version.txt', "example\n1.2.0\nexample,,example,example,missing.php,1,0\n4.0.0\n");

        self::assertSame('4.0.0', autoupdateLoadModManifest($this->directory . '/example', 'another-folder')['requires_ogspy']);
    }

    public function testMalformedOgspyMetadataDoesNotFallBack(): void
    {
        $metadata = $this->ogspyMetadata();
        unset($metadata['requires_ogspy']);
        $this->composerManifest($metadata);

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example');
    }

    public function testModuleRootMustMatchRequestedModule(): void
    {
        $this->composerManifest($this->ogspyMetadata());

        $this->expectException(UnexpectedValueException::class);
        autoupdateLoadModManifest($this->directory . '/example', 'other');
    }

    public function testAutoUpdateModuleUsesComposerOnly(): void
    {
        $root = dirname(__DIR__);
        self::assertFileDoesNotExist($root . '/version.txt');
        $manifest = autoupdateLoadModManifest($root, 'autoupdate');
        $composer = json_decode(file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $manifest['version']);
        self::assertSame($composer['version'], $manifest['version']);
        self::assertSame('4.1.0', $manifest['requires_ogspy']);
        self::assertSame("version.txt\n", file_get_contents($root . '/obsolete.list'));
    }
}
