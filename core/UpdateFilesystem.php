<?php

final class AutoupdateFilesystemException extends RuntimeException
{
}

/** @return array{root: string, entries: int} */
function autoupdateInspectArchive(ZipArchive $zip, bool $singleRoot): array
{
    $root = null;
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $stat = $zip->statIndex($index);
        $name = $stat['name'] ?? '';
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
        if ($singleRoot) {
            $root ??= $parts[0];
            if ($root !== $parts[0]) {
                throw new AutoupdateFilesystemException('Archive has multiple root directories.');
            }
        }
    }
    if ($zip->numFiles === 0 || ($singleRoot && $root === null)) {
        throw new AutoupdateFilesystemException('Archive is empty.');
    }
    return ['root' => $root ?? '', 'entries' => $zip->numFiles];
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
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/**
 * Prepare a complete candidate before touching the installed directory.
 * The optional copier permits deterministic failure tests.
 */
function autoupdateApplyDirectory(string $source, string $target, ?callable $copier = null): void
{
    $copier ??= autoupdateCopyTree(...);
    $suffix = bin2hex(random_bytes(8));
    $candidate = $target . '.candidate-' . $suffix;
    $backup = $target . '.backup-' . $suffix;
    $hadTarget = is_dir($target);
    try {
        if ($hadTarget) {
            $copier($target, $candidate);
        }
        $copier($source, $candidate);
        if ($hadTarget && !rename($target, $backup)) {
            throw new AutoupdateFilesystemException('Cannot back up installed directory.');
        }
        if (!rename($candidate, $target)) {
            if ($hadTarget) {
                rename($backup, $target);
            }
            throw new AutoupdateFilesystemException('Cannot activate update.');
        }
        if ($hadTarget) {
            autoupdateRemoveTree($backup);
        }
    } finally {
        if (file_exists($candidate)) {
            autoupdateRemoveTree($candidate);
        }
    }
}
