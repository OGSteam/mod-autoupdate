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

    public function testComposerModuleArchiveIsExtractedWithoutVersionTxt(): void
    {
        $composer = ['extra' => ['ogspy' => [
            'title' => 'example', 'menu' => 'Example', 'action' => 'example',
            'root' => 'example', 'link' => 'example.php', 'active' => true,
            'admin_only' => false, 'version' => '2.0.0', 'requires_ogspy' => '4.1.0',
        ]]];
        $path = $this->archive([
            'owner-mod-example/composer.json' => json_encode($composer, JSON_THROW_ON_ERROR),
            'owner-mod-example/example.php' => '<?php',
        ]);
        $source = autoupdateExtractModuleArchive($path, $this->directory . '/stage');
        self::assertFileExists($source . '/composer.json');
    }

    public function testArchiveWithBothManifestFormatsIsRejected(): void
    {
        $path = $this->archive([
            'owner-mod-example/composer.json' => '{}',
            'owner-mod-example/version.txt' => 'legacy',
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
        $backup = autoupdateApplyDirectory($this->directory . '/source', $this->directory . '/target');
        self::assertSame('old', file_get_contents($this->directory . '/target/old.txt'));
        self::assertSame('new', file_get_contents($this->directory . '/target/new.txt'));
        self::assertIsString($backup);
        self::assertSame('old', file_get_contents($backup . '/old.txt'));
    }

    public function testFirstModuleInstallActivatesDirectoryAndRunsInstallStep(): void
    {
        mkdir($this->directory . '/source');
        file_put_contents($this->directory . '/source/version.txt', 'new');
        file_put_contents($this->directory . '/source/install.php', '<?php');
        file_put_contents($this->directory . '/source/obsolete.list', "removed.php\n");
        $installRan = false;

        $backup = autoupdateApplyDirectory(
            $this->directory . '/source',
            $this->directory . '/target',
            null,
            function () use (&$installRan): void {
                self::assertSame('new', file_get_contents($this->directory . '/target/version.txt'));
                self::assertFileExists($this->directory . '/target/install.php');
                $installRan = true;
            }
        );

        self::assertNull($backup);
        self::assertTrue($installRan);
        self::assertSame([], glob($this->directory . '/target.backup-*'));
    }

    public function testFirstModuleInstallFailureRemovesActivatedDirectory(): void
    {
        mkdir($this->directory . '/source');
        file_put_contents($this->directory . '/source/version.txt', 'new');

        try {
            autoupdateApplyDirectory(
                $this->directory . '/source',
                $this->directory . '/target',
                null,
                static function (): never {
                    throw new AutoupdateFilesystemException('Install script failed.');
                }
            );
            self::fail('Install failure was expected.');
        } catch (AutoupdateFilesystemException $exception) {
            self::assertSame('Install script failed.', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->directory . '/target');
        self::assertSame([], glob($this->directory . '/target.candidate-*'));
    }

    public function testAutoupdateCanUpdateItselfFromStagingInsideItsDirectory(): void
    {
        $target = $this->directory . '/autoupdate';
        $source = $target . '/tmp/stage/repository';
        mkdir($source, 0700, true);
        file_put_contents($target . '/version.txt', 'old');
        file_put_contents($source . '/version.txt', 'new');

        $backup = autoupdateApplyDirectory(
            $source,
            $target,
            null,
            static function () use ($target): void {
                self::assertSame('new', file_get_contents($target . '/version.txt'));
            }
        );

        self::assertSame('old', file_get_contents($backup . '/version.txt'));
        self::assertSame('new', file_get_contents($target . '/version.txt'));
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

    public function testModuleMigrationFailureRestoresPreviousDirectory(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/version.txt', 'new');
        file_put_contents($this->directory . '/target/version.txt', 'old');

        try {
            autoupdateApplyDirectory(
                $this->directory . '/source',
                $this->directory . '/target',
                null,
                static function (): never {
                    throw new AutoupdateFilesystemException('Migration failed.');
                }
            );
            self::fail('Migration failure was expected.');
        } catch (AutoupdateFilesystemException $exception) {
            self::assertSame('Migration failed.', $exception->getMessage());
        }
        self::assertSame('old', file_get_contents($this->directory . '/target/version.txt'));
    }

    public function testOgspyOverlayKeepsRecoverableBackup(): void
    {
        mkdir($this->directory . '/source/install', 0700, true);
        mkdir($this->directory . '/target/install', 0700, true);
        file_put_contents($this->directory . '/source/index.php', 'new');
        file_put_contents($this->directory . '/source/install/version.php', 'new version');
        file_put_contents($this->directory . '/target/index.php', 'old');
        $backup = autoupdateApplyOverlay(
            $this->directory . '/source',
            $this->directory . '/target',
            $this->directory . '/backups'
        );
        self::assertSame('new', file_get_contents($this->directory . '/target/index.php'));
        self::assertSame('new version', file_get_contents($this->directory . '/target/install/version.php'));
        self::assertSame('old', file_get_contents($backup . '/files/index.php'));
        self::assertSame(['install/version.php'], json_decode(file_get_contents($backup . '/new-files.json'), true));
    }

    public function testOgspyUpdateLeavesInstalledModulesAndStagingUntouched(): void
    {
        $target = $this->directory . '/ogspy';
        $source = $target . '/mod/autoupdate/tmp/stage';
        mkdir($source . '/mod/autoupdate', 0700, true);
        mkdir($source . '/mod/xtense', 0700, true);
        file_put_contents($source . '/index.php', 'new core');
        file_put_contents($source . '/mod/autoupdate/autoupdate.php', 'bundled autoupdate');
        file_put_contents($source . '/mod/xtense/xtense.php', 'bundled xtense');
        file_put_contents($target . '/index.php', 'old core');
        file_put_contents($target . '/mod/autoupdate/autoupdate.php', 'installed autoupdate');
        mkdir($target . '/mod/xtense');
        file_put_contents($target . '/mod/xtense/xtense.php', 'installed xtense');

        $backup = autoupdateApplyOverlay($source, $target, $this->directory . '/backups');

        self::assertSame('new core', file_get_contents($target . '/index.php'));
        self::assertSame('installed autoupdate', file_get_contents($target . '/mod/autoupdate/autoupdate.php'));
        self::assertSame('installed xtense', file_get_contents($target . '/mod/xtense/xtense.php'));
        self::assertFileExists($source . '/index.php');
        self::assertFileDoesNotExist($backup . '/files/mod/autoupdate/autoupdate.php');
    }

    public function testOgspyObsoleteListCannotRemoveModuleFiles(): void
    {
        mkdir($this->directory . '/source/install', 0700, true);
        mkdir($this->directory . '/target/mod/autoupdate', 0700, true);
        file_put_contents($this->directory . '/source/index.php', 'new');
        file_put_contents($this->directory . '/source/install/obsolete.list', "mod/autoupdate/autoupdate.php\n");
        file_put_contents($this->directory . '/target/mod/autoupdate/autoupdate.php', 'installed');

        $this->expectException(AutoupdateFilesystemException::class);
        try {
            autoupdateApplyOverlay($this->directory . '/source', $this->directory . '/target', $this->directory . '/backups');
        } finally {
            self::assertSame('installed', file_get_contents($this->directory . '/target/mod/autoupdate/autoupdate.php'));
        }
    }

    public function testModuleObsoleteListRemovesOnlyNamedFilesAndKeepsOriginalBackup(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/version.txt', 'new');
        file_put_contents($this->directory . '/source/obsolete.list', "old.php\n");
        file_put_contents($this->directory . '/target/version.txt', 'old');
        file_put_contents($this->directory . '/target/old.php', 'obsolete');
        file_put_contents($this->directory . '/target/local.txt', 'keep');

        $backup = autoupdateApplyDirectory($this->directory . '/source', $this->directory . '/target');

        self::assertFileDoesNotExist($this->directory . '/target/old.php');
        self::assertSame('keep', file_get_contents($this->directory . '/target/local.txt'));
        self::assertSame('obsolete', file_get_contents($backup . '/old.php'));
    }

    public function testModuleObsoleteFileReturnsAfterUpdateScriptFailure(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/obsolete.list', "old.php\n");
        file_put_contents($this->directory . '/target/old.php', 'old');

        try {
            autoupdateApplyDirectory(
                $this->directory . '/source',
                $this->directory . '/target',
                null,
                static function (): never {
                    throw new AutoupdateFilesystemException('Update script failed.');
                }
            );
            self::fail('Update script failure was expected.');
        } catch (AutoupdateFilesystemException $exception) {
            self::assertSame('Update script failed.', $exception->getMessage());
        }
        self::assertSame('old', file_get_contents($this->directory . '/target/old.php'));
    }

    public function testOgspyObsoleteListRestoresDeletedFileAfterMigrationFailure(): void
    {
        mkdir($this->directory . '/source/install', 0700, true);
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/index.php', 'new');
        file_put_contents($this->directory . '/source/install/obsolete.list', "old.php\n");
        file_put_contents($this->directory . '/target/index.php', 'old');
        file_put_contents($this->directory . '/target/old.php', 'obsolete');

        try {
            autoupdateApplyOverlay(
                $this->directory . '/source',
                $this->directory . '/target',
                $this->directory . '/backups',
                static function (): never {
                    throw new AutoupdateFilesystemException('Migration failed.');
                }
            );
            self::fail('Migration failure was expected.');
        } catch (AutoupdateFilesystemException $exception) {
            self::assertSame('Migration failed.', $exception->getMessage());
        }
        self::assertSame('old', file_get_contents($this->directory . '/target/index.php'));
        self::assertSame('obsolete', file_get_contents($this->directory . '/target/old.php'));
    }

    public function testOgspyObsoleteListDeletesNamedFileOnSuccess(): void
    {
        mkdir($this->directory . '/source/install', 0700, true);
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/index.php', 'new');
        file_put_contents($this->directory . '/source/install/obsolete.list', "old.php\n");
        file_put_contents($this->directory . '/target/old.php', 'obsolete');
        file_put_contents($this->directory . '/target/local.txt', 'keep');

        $backup = autoupdateApplyOverlay($this->directory . '/source', $this->directory . '/target', $this->directory . '/backups');

        self::assertFileDoesNotExist($this->directory . '/target/old.php');
        self::assertSame('keep', file_get_contents($this->directory . '/target/local.txt'));
        self::assertSame('obsolete', file_get_contents($backup . '/files/old.php'));
        self::assertSame(['index.php', 'install/obsolete.list'], json_decode(file_get_contents($backup . '/new-files.json'), true));
    }

    public function testObsoleteListRejectsTraversalBeforeChangingInstallation(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/obsolete.list', "../outside.php\n");
        file_put_contents($this->directory . '/target/version.txt', 'old');

        $this->expectException(AutoupdateFilesystemException::class);
        try {
            autoupdateApplyDirectory($this->directory . '/source', $this->directory . '/target');
        } finally {
            self::assertSame('old', file_get_contents($this->directory . '/target/version.txt'));
        }
    }

    public function testBackupManifestDoesNotReplaceSameNamedApplicationFile(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/new-files.json', 'new');
        file_put_contents($this->directory . '/target/new-files.json', 'old');

        $backup = autoupdateApplyOverlay(
            $this->directory . '/source',
            $this->directory . '/target',
            $this->directory . '/backups'
        );

        self::assertSame('old', file_get_contents($backup . '/files/new-files.json'));
        self::assertSame([], json_decode(file_get_contents($backup . '/new-files.json'), true));
    }

    public function testOgspyPartialCopyAndMigrationFailuresRestoreFiles(): void
    {
        foreach (['copy', 'migration'] as $failure) {
            mkdir($this->directory . '/source');
            mkdir($this->directory . '/target');
            file_put_contents($this->directory . '/source/index.php', 'new');
            file_put_contents($this->directory . '/source/other.php', 'new');
            file_put_contents($this->directory . '/target/index.php', 'old');
            $copies = 0;
            try {
                autoupdateApplyOverlay(
                    $this->directory . '/source',
                    $this->directory . '/target',
                    $this->directory . '/backups',
                    $failure === 'migration' ? static function (): never {
                        throw new AutoupdateFilesystemException('Migration failed.');
                    } : null,
                    $failure === 'copy' ? static function (string $source, string $target) use (&$copies): void {
                        autoupdateReplaceFile($source, $target);
                        if (++$copies === 1) {
                            throw new AutoupdateFilesystemException('Copy failed.');
                        }
                    } : null
                );
                self::fail('Failure was expected.');
            } catch (AutoupdateFilesystemException) {
                self::assertSame('old', file_get_contents($this->directory . '/target/index.php'));
                self::assertFileDoesNotExist($this->directory . '/target/other.php');
            }
            autoupdateRemoveTree($this->directory . '/source');
            autoupdateRemoveTree($this->directory . '/target');
        }
    }

    public function testBackupPreparationFailureDoesNotDeleteExistingTarget(): void
    {
        mkdir($this->directory . '/source');
        mkdir($this->directory . '/target');
        file_put_contents($this->directory . '/source/a.php', 'new');
        file_put_contents($this->directory . '/source/z.php', 'new');
        file_put_contents($this->directory . '/target/a.php', 'old');
        mkdir($this->directory . '/target/z.php');

        $this->expectException(AutoupdateFilesystemException::class);
        try {
            autoupdateApplyOverlay($this->directory . '/source', $this->directory . '/target', $this->directory . '/backups');
        } finally {
            self::assertSame('old', file_get_contents($this->directory . '/target/a.php'));
            self::assertDirectoryExists($this->directory . '/target/z.php');
            self::assertSame([], glob($this->directory . '/backups/ogspy-*'));
        }
    }

    public function testEmptyDownloadDoesNotCreateAnArchive(): void
    {
        $this->expectException(AutoupdateFilesystemException::class);
        autoupdateSaveArchive('', $this->directory);
    }

    public function testDownloadUsesUniqueNamesAndRejectsOversize(): void
    {
        $first = autoupdateSaveArchive('abc', $this->directory, 3);
        $second = autoupdateSaveArchive('def', $this->directory, 3);
        self::assertNotSame($first, $second);
        self::assertSame('abc', file_get_contents($first));
        try {
            autoupdateSaveArchive('abcd', $this->directory, 3);
            self::fail('Oversized download was accepted.');
        } catch (AutoupdateFilesystemException) {
            self::assertCount(2, glob($this->directory . '/download-*.zip'));
        }
    }

    public function testOversizedZipEntryIsRejectedBeforeExtraction(): void
    {
        $path = $this->archive(['root/version.txt' => 'too large']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            autoupdateInspectArchive($zip, true, 3);
            self::fail('Oversized ZIP was accepted.');
        } catch (AutoupdateFilesystemException) {
            self::assertDirectoryDoesNotExist($this->directory . '/stage');
        } finally {
            $zip->close();
        }
    }
}
