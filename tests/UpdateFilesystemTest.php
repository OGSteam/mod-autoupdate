<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/UpdateFilesystem.php';

final class UpdateFilesystemTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/autoupdate-fs-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        autoupdateRemoveTree($this->directory);
    }

    /** @param array<string, string> $entries */
    private function archive(array $entries): string
    {
        $path = $this->directory . '/update.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $contents) {
            self::assertTrue($zip->addFromString($name, $contents));
        }
        $zip->close();
        return $path;
    }

    public function testValidArchiveIsExtractedUnderSingleRoot(): void
    {
        $path = $this->archive(['owner-mod-example/version.txt' => '1.0']);
        $source = autoupdateExtractModuleArchive($path, $this->directory . '/stage');
        self::assertSame('1.0', file_get_contents($source . '/version.txt'));
    }

    public function testComposerArchiveIsExtractedUnderSingleRoot(): void
    {
        $path = $this->archive(['owner-mod-example/composer.json' => '{"extra":{"ogspy":{}}}']);
        $source = autoupdateExtractModuleArchive($path, $this->directory . '/stage');
        self::assertFileExists($source . '/composer.json');
    }

    public function testArchiveWithBothManifestsIsRejected(): void
    {
        $path = $this->archive([
            'owner-mod-example/composer.json' => '{}',
            'owner-mod-example/version.txt' => '1.0',
        ]);
        $this->expectException(AutoupdateFilesystemException::class);
        autoupdateExtractModuleArchive($path, $this->directory . '/stage');
    }

    public function testOgspyReleaseIsDeployedFromArchiveRoot(): void
    {
        $path = $this->archive([
            './index.php' => 'new index',
            './install/version.php' => 'new version',
        ]);
        $source = autoupdateExtractOgspyArchive($path, $this->directory . '/stage');
        mkdir($this->directory . '/installed');
        autoupdateCopyTree($source, $this->directory . '/installed');
        self::assertSame('new index', file_get_contents($this->directory . '/installed/index.php'));
        self::assertSame('new version', file_get_contents($this->directory . '/installed/install/version.php'));
        self::assertDirectoryDoesNotExist($this->directory . '/installed/stage');
    }

    public function testWrongArchiveLayoutIsRejectedForBothDeploymentTypes(): void
    {
        $ogspyZipball = $this->archive(['owner-ogspy-sha/index.php' => 'wrong']);
        try {
            autoupdateExtractOgspyArchive($ogspyZipball, $this->directory . '/ogspy-stage');
            self::fail('A GitHub zipball is not an OGSpy release package.');
        } catch (AutoupdateFilesystemException) {
            self::assertFileDoesNotExist($this->directory . '/ogspy-stage/index.php');
        }

        $moduleWithoutVersion = $this->archive(['owner-mod-example/index.php' => 'wrong']);
        $this->expectException(AutoupdateFilesystemException::class);
        autoupdateExtractModuleArchive($moduleWithoutVersion, $this->directory . '/module-stage');
    }

    public function testMaliciousEntriesAreRejectedBeforeExtraction(): void
    {
        foreach (['../escape', '/absolute', 'folder/../escape', 'folder\\escape', 'C:/escape'] as $name) {
            $path = $this->archive([$name => 'bad']);
            try {
                autoupdateExtractArchive($path, $this->directory . '/stage', true);
                self::fail('Unsafe archive entry was accepted.');
            } catch (RuntimeException) {
                self::assertDirectoryDoesNotExist($this->directory . '/stage');
            }
        }
    }

    public function testEmptyAndMultipleRootArchivesAreRejected(): void
    {
        foreach ([[], ['first/file' => 'a', 'second/file' => 'b']] as $entries) {
            $path = $this->archive($entries);
            try {
                autoupdateExtractArchive($path, $this->directory . '/stage', true);
                self::fail('Invalid archive was accepted.');
            } catch (RuntimeException) {
                self::assertDirectoryDoesNotExist($this->directory . '/stage');
            }
        }
    }

    public function testSymlinkEntryIsRejected(): void
    {
        $path = $this->archive(['root/link' => 'target']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->setExternalAttributesName('root/link', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        $zip->close();

        $this->expectException(RuntimeException::class);
        autoupdateExtractArchive($path, $this->directory . '/stage', true);
    }

    public function testSuccessfulCopyPreservesExistingFilesAndAddsNewOnes(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/new.txt', 'new');
        file_put_contents($this->directory . '/target/old.txt', 'old');
        autoupdateApplyDirectory($this->directory . '/source', $this->directory . '/target');
        self::assertSame('old', file_get_contents($this->directory . '/target/old.txt'));
        self::assertSame('new', file_get_contents($this->directory . '/target/new.txt'));
        self::assertSame([], glob($this->directory . '/target.backup-*'));
    }

    public function testPartialCopyFailureLeavesInstallationUntouched(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/new.txt', 'new');
        file_put_contents($this->directory . '/target/old.txt', 'old');
        $copies = 0;
        try {
            autoupdateApplyDirectory(
                $this->directory . '/source',
                $this->directory . '/target',
                static function (string $source, string $destination) use (&$copies): void {
                    autoupdateCopyTree($source, $destination);
                    if (++$copies === 2) {
                        throw new RuntimeException('Partial copy failure');
                    }
                }
            );
            self::fail('Failure was expected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Partial copy failure', $exception->getMessage());
        }
        self::assertSame('old', file_get_contents($this->directory . '/target/old.txt'));
        self::assertFileDoesNotExist($this->directory . '/target/new.txt');
        self::assertSame([], glob($this->directory . '/target.candidate-*'));
    }
}
