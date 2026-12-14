<?php

final class AutoupdateFilesystemException extends RuntimeException
{
}

const AUTOUPDATE_MAX_ARCHIVE_BYTES = 104857600;
const AUTOUPDATE_MAX_UNPACKED_BYTES = 524288000;

function autoupdateSaveArchive(string|false $body, string $temporaryRoot, int $maxBytes = AUTOUPDATE_MAX_ARCHIVE_BYTES): string
{
    if ($body === false || $body === '' || strlen($body) > $maxBytes) {
        throw new AutoupdateFilesystemException('Download is empty or exceeds the size limit.');
    }
    $path = $temporaryRoot . '/download-' . bin2hex(random_bytes(8)) . '.zip';
    if (file_put_contents($path, $body, LOCK_EX) !== strlen($body)) {
        if (is_file($path) && !unlink($path)) {
            throw new AutoupdateFilesystemException('Cannot remove incomplete download.');
        }
        throw new AutoupdateFilesystemException('Cannot save downloaded archive.');
    }
    return $path;
}

/** @return array{root: string, entries: int} */
function autoupdateInspectArchive(ZipArchive $zip, bool $singleRoot, int $maxUnpackedBytes = AUTOUPDATE_MAX_UNPACKED_BYTES): array
{
    $root = null;
    $validEntries = 0;
    $unpackedBytes = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $stat = $zip->statIndex($index);
        $unpackedBytes += (int)($stat['size'] ?? 0);
        if ($unpackedBytes > $maxUnpackedBytes) {
            throw new AutoupdateFilesystemException('Archive exceeds the extracted size limit.');
        }
        $name = (string)($stat['name'] ?? '');
        if (!$singleRoot && ($name === '.' || $name === './')) {
            continue;
        }
        $parts = autoupdateValidateArchiveEntry($zip, $index, $name, $singleRoot);
        if ($singleRoot) {
            $root ??= $parts[0];
            if ($root !== $parts[0]) {
                throw new AutoupdateFilesystemException('Archive has multiple root directories.');
            }
        }
        $validEntries++;
    }
    if ($validEntries === 0 || ($singleRoot && $root === null)) {
        throw new AutoupdateFilesystemException('Archive is empty.');
    }
    return ['root' => $root ?? '', 'entries' => $validEntries];
}

/** @return array<int, string> */
function autoupdateValidateArchiveEntry(ZipArchive $zip, int $index, string $name, bool $singleRoot): array
{
    if (!$singleRoot && str_starts_with($name, './')) {
        $name = substr($name, 2);
    }
    $parts = explode('/', rtrim($name, '/'));
    if ($name === '' || str_contains($name, '\\') || str_starts_with($name, '/')
        || preg_match('/^[a-zA-Z]:/', $name) === 1
        || in_array('..', $parts, true) || in_array('.', $parts, true)
        || in_array('', $parts, true)) {
        throw new AutoupdateFilesystemException('Unsafe archive entry.');
    }
    $attributes = 0;
    $operatingSystem = 0;
    $zip->getExternalAttributesIndex($index, $operatingSystem, $attributes);
    $mode = ($attributes >> 16) & 0170000;
    if ($mode !== 0 && $mode !== 0100000 && $mode !== 0040000) {
        throw new AutoupdateFilesystemException('Archive contains a link or special file.');
    }
    return $parts;
}

function autoupdateExtractArchive(string $archiveFile, string $destination, bool $singleRoot): string
{
    $zip = new ZipArchive();
    if ($zip->open($archiveFile) !== true) {
        throw new AutoupdateFilesystemException('Archive cannot be opened.');
    }
    try {
        $info = autoupdateInspectArchive($zip, $singleRoot);
        if (!mkdir($destination, 0700, true) || !$zip->extractTo($destination)) {
            throw new AutoupdateFilesystemException('Archive extraction failed.');
        }
        return $singleRoot ? $destination . '/' . $info['root'] : $destination;
    } finally {
        $zip->close();
    }
}

function autoupdateExtractModuleArchive(string $archiveFile, string $destination): string
{
    $source = autoupdateExtractArchive($archiveFile, $destination, true);
    $hasComposer = is_file($source . '/composer.json');
    $hasVersionTxt = is_file($source . '/version.txt');
    if ($hasComposer && $hasVersionTxt) {
        throw new AutoupdateFilesystemException('Module archive contains both composer.json and version.txt.');
    }
    if (!$hasComposer && !$hasVersionTxt) {
        throw new AutoupdateFilesystemException('Module archive has no composer.json or version.txt.');
    }
    return $source;
}

function autoupdateExtractOgspyArchive(string $archiveFile, string $destination): string
{
    $source = autoupdateExtractArchive($archiveFile, $destination, false);
    if (!is_file($source . '/index.php') || !is_file($source . '/install/version.php')) {
        throw new AutoupdateFilesystemException('OGSpy release archive has an invalid root layout.');
    }
    return $source;
}

function autoupdateCopyTree(string $source, string $destination): void
{
    if (is_link($source) || is_link($destination)) {
        throw new AutoupdateFilesystemException('Links are not allowed in updates.');
    }
    if (is_dir($source)) {
        if (!is_dir($destination) && !mkdir($destination, 0700, true)) {
            throw new AutoupdateFilesystemException('Cannot create update directory.');
        }
        foreach (new DirectoryIterator($source) as $entry) {
            if (!$entry->isDot()) {
                autoupdateCopyTree($entry->getPathname(), $destination . '/' . $entry->getFilename());
            }
        }
    } elseif (!copy($source, $destination)) {
        throw new AutoupdateFilesystemException('Cannot copy update file.');
    }
}

function autoupdateRemoveTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (new DirectoryIterator($path) as $entry) {
            if (!$entry->isDot()) {
                autoupdateRemoveTree($entry->getPathname());
            }
        }
        if (!rmdir($path)) {
            throw new AutoupdateFilesystemException('Cannot remove update directory.');
        }
    } elseif (file_exists($path) || is_link($path)) {
        if (!unlink($path)) {
            throw new AutoupdateFilesystemException('Cannot remove update file.');
        }
    }
}

/** @return array<int, string> */
function autoupdateReadObsoleteFiles(string $source, string $manifest): array
{
    $path = $source . '/' . $manifest;
    if (!is_file($path)) {
        return [];
    }
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new AutoupdateFilesystemException('Cannot read obsolete file list.');
    }
    $obsolete = [];
    foreach (preg_split('/\R/', $contents) as $line) {
        $relative = trim($line);
        if ($relative === '' || str_starts_with($relative, '#')) {
            continue;
        }
        $parts = explode('/', $relative);
        if (str_starts_with($relative, '/') || preg_match('/[\\\\\x00-\x1f<>:"|?*]/', $relative) === 1
            || array_intersect($parts, ['', '.', '..']) !== []) {
            throw new AutoupdateFilesystemException('Unsafe obsolete file path.');
        }
        if (file_exists($source . '/' . $relative)) {
            throw new AutoupdateFilesystemException('Obsolete file is present in the new release.');
        }
        $obsolete[] = $relative;
    }
    return array_values(array_unique($obsolete));
}

/**
 * Prepare a complete candidate before touching the installed directory.
 * The optional copier permits deterministic failure tests.
 */
function autoupdateApplyDirectory(string $source, string $target, ?callable $copier = null, ?callable $afterApply = null): ?string
{
    $copier ??= autoupdateCopyTree(...);
    $suffix = bin2hex(random_bytes(8));
    $candidate = $target . '.candidate-' . $suffix;
    $backup = $target . '.backup-' . $suffix;
    $hadTarget = is_dir($target);
    $obsolete = autoupdateReadObsoleteFiles($source, 'obsolete.list');
    try {
        if ($hadTarget) {
            $copier($target, $candidate);
        }
        $copier($source, $candidate);
        foreach ($obsolete as $relative) {
            autoupdateRemoveTree($candidate . '/' . $relative);
        }
        if ($hadTarget && !rename($target, $backup)) {
            throw new AutoupdateFilesystemException('Cannot back up installed directory.');
        }
        if (!rename($candidate, $target)) {
            throw new AutoupdateFilesystemException('Cannot activate update.');
        }
        $afterApply?->__invoke();
        return $hadTarget ? $backup : null;
    } catch (Throwable $exception) {
        autoupdateRestoreDirectory($target, $backup, $hadTarget, $exception);
        throw $exception;
    } finally {
        if (file_exists($candidate)) {
            autoupdateRemoveTree($candidate);
        }
    }
}

function autoupdateRestoreDirectory(string $target, string $backup, bool $hadTarget, Throwable $cause): void
{
    if (is_dir($backup)) {
        if (is_dir($target)) {
            autoupdateRemoveTree($target);
        }
        if (!rename($backup, $target)) {
            throw new AutoupdateFilesystemException('Rollback failed; backup retained at ' . $backup, 0, $cause);
        }
    } elseif (!$hadTarget && is_dir($target)) {
        autoupdateRemoveTree($target);
    }
}

/** @return array<int, string> */
function autoupdateListUpdateFiles(string $root): array
{
    $files = [];
    $walk = static function (string $directory, string $prefix) use (&$walk, &$files): void {
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            $relative = $prefix . $entry->getFilename();
            if ($entry->isLink()) {
                throw new AutoupdateFilesystemException('Links are not allowed in updates.');
            }
            if ($entry->isDir()) {
                $walk($entry->getPathname(), $relative . '/');
            } elseif ($entry->isFile()) {
                $files[] = $relative;
            } else {
                throw new AutoupdateFilesystemException('Special files are not allowed in updates.');
            }
        }
    };
    $walk($root, '');
    return $files;
}

function autoupdateIsModulePath(string $relative): bool
{
    $path = strtolower($relative);
    return $path === 'mod' || str_starts_with($path, 'mod/');
}

function autoupdateReplaceFile(string $source, string $destination): void
{
    $temporary = $destination . '.autoupdate-' . bin2hex(random_bytes(6));
    try {
        if (!copy($source, $temporary) || !rename($temporary, $destination)) {
            throw new AutoupdateFilesystemException('Cannot replace update file.');
        }
    } finally {
        if (is_file($temporary) && !unlink($temporary)) {
            throw new AutoupdateFilesystemException('Cannot remove temporary update file.');
        }
    }
}

function autoupdateAssertSafeTarget(string $targetRoot, string $relative): void
{
    $current = $targetRoot;
    foreach (explode('/', $relative) as $component) {
        $current .= '/' . $component;
        if (is_link($current)) {
            throw new AutoupdateFilesystemException('Update target contains a link.');
        }
    }
}

/**
 * Overlay the OGSpy release at the application root. The backup remains available
 * after success and is used to restore every replaced file on failure.
 */
function autoupdateApplyOverlay(
    string $source,
    string $target,
    string $backupRoot,
    ?callable $afterApply = null,
    ?callable $replaceFile = null
): string {
    $replaceFile ??= autoupdateReplaceFile(...);
    $files = array_values(array_filter(
        autoupdateListUpdateFiles($source),
        static fn(string $relative): bool => !autoupdateIsModulePath($relative)
    ));
    $obsolete = autoupdateReadObsoleteFiles($source, 'install/obsolete.list');
    foreach ($obsolete as $relative) {
        if (autoupdateIsModulePath($relative)) {
            throw new AutoupdateFilesystemException('OGSpy release cannot remove module files.');
        }
    }
    $affected = array_merge($files, $obsolete);
    autoupdateValidateOverlayTargets($affected, $target);
    $backup = $backupRoot . '/ogspy-' . bin2hex(random_bytes(8));
    if (is_link($backupRoot)) {
        throw new AutoupdateFilesystemException('Update backup directory contains a link.');
    }
    if (!is_dir($backupRoot) && !mkdir($backupRoot, 0700, true)) {
        throw new AutoupdateFilesystemException('Cannot create backup directory.');
    }
    if (!mkdir($backup, 0700)) {
        throw new AutoupdateFilesystemException('Cannot create update backup.');
    }

    $backupReady = false;
    try {
        [, $created] = autoupdatePrepareOverlayBackup($affected, $target, $backup);
        $created = array_values(array_intersect($created, $files));
        if (file_put_contents($backup . '/new-files.json', json_encode($created, JSON_THROW_ON_ERROR)) === false) {
            throw new AutoupdateFilesystemException('Cannot write backup manifest.');
        }
        $backupReady = true;
        autoupdateReplaceOverlayFiles($files, $source, $target, $replaceFile);
        autoupdateRemoveObsoleteOverlayFiles($obsolete, $target);
        $afterApply?->__invoke();
        return $backup;
    } catch (Throwable $exception) {
        if (!$backupReady) {
            autoupdateRemoveTree($backup);
            throw $exception;
        }
        try {
            autoupdateRestoreOverlay($affected, $target, $backup, $replaceFile);
        } catch (Throwable $rollbackFailure) {
            throw new AutoupdateFilesystemException('OGSpy rollback failed; backup retained at ' . $backup, 0, $rollbackFailure);
        }
        throw $exception;
    }
}

/** @param array<int, string> $files */
function autoupdateValidateOverlayTargets(array $files, string $target): void
{
    if ($files === []) {
        throw new AutoupdateFilesystemException('Update contains no files.');
    }
    foreach ($files as $relative) {
        autoupdateAssertSafeTarget($target, $relative);
        if ($target === '.' && ($relative === 'autoupdate-backups'
            || str_starts_with($relative, 'autoupdate-backups/'))) {
            throw new AutoupdateFilesystemException('Release cannot replace update backups.');
        }
    }
}

/** @param array<int, string> $files @return array{array<int, string>, array<int, string>} */
function autoupdatePrepareOverlayBackup(array $files, string $target, string $backup): array
{
    $existing = [];
    $created = [];
    foreach ($files as $relative) {
        $destination = $target . '/' . $relative;
        if (is_dir($destination)) {
            throw new AutoupdateFilesystemException('Unsafe target file.');
        }
        if (!is_file($destination)) {
            $created[] = $relative;
            continue;
        }
        $backupFile = $backup . '/files/' . $relative;
        $parent = dirname($backupFile);
        if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
            throw new AutoupdateFilesystemException('Cannot prepare backup directory.');
        }
        if (!copy($destination, $backupFile)) {
            throw new AutoupdateFilesystemException('Cannot back up target file.');
        }
        $existing[] = $relative;
    }
    return [$existing, $created];
}

/** @param array<int, string> $files */
function autoupdateReplaceOverlayFiles(array $files, string $source, string $target, callable $replaceFile): void
{
    foreach ($files as $relative) {
        $destination = $target . '/' . $relative;
        $parent = dirname($destination);
        if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
            throw new AutoupdateFilesystemException('Cannot prepare target directory.');
        }
        $replaceFile($source . '/' . $relative, $destination);
    }
}

/** @param array<int, string> $files */
function autoupdateRemoveObsoleteOverlayFiles(array $files, string $target): void
{
    foreach ($files as $relative) {
        $path = $target . '/' . $relative;
        if (is_dir($path)) {
            throw new AutoupdateFilesystemException('Obsolete OGSpy path is a directory.');
        }
        if (is_file($path) && !unlink($path)) {
            throw new AutoupdateFilesystemException('Cannot remove obsolete OGSpy file.');
        }
    }
}

/** @param array<int, string> $files */
function autoupdateRestoreOverlay(array $files, string $target, string $backup, callable $replaceFile): void
{
    foreach ($files as $relative) {
        $backupFile = $backup . '/files/' . $relative;
        $destination = $target . '/' . $relative;
        if (is_file($backupFile)) {
            $replaceFile($backupFile, $destination);
        } elseif (is_file($destination) && !unlink($destination)) {
            throw new AutoupdateFilesystemException('Cannot remove newly installed file.');
        }
    }
}
