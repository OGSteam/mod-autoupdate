<?php

/**
 * Read the OGSpy metadata used by AutoUpdate from a module directory.
 * A module contains either composer.json with extra.ogspy or legacy version.txt.
 */
function autoupdateLoadModManifest(string $directory, ?string $expectedRoot = null): array
{
    $composerFile = $directory . '/composer.json';
    $versionFile = $directory . '/version.txt';
    if (is_file($composerFile) && is_file($versionFile)) {
        throw new UnexpectedValueException('Module cannot contain both composer.json and version.txt.');
    }
    $mod = null;
    if (is_file($composerFile)) {
        try {
            $composer = json_decode((string)file_get_contents($composerFile), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Invalid module composer.json.', 0, $exception);
        }

        if (is_array($composer) && isset($composer['extra']) && is_array($composer['extra'])
            && array_key_exists('ogspy', $composer['extra'])) {
            $mod = $composer['extra']['ogspy'];
            if (!is_array($mod)) {
                throw new UnexpectedValueException('Invalid extra.ogspy metadata.');
            }
            foreach (['title', 'menu', 'action', 'root', 'link', 'requires_ogspy'] as $field) {
                if (!isset($mod[$field]) || !is_string($mod[$field]) || trim($mod[$field]) === '') {
                    throw new UnexpectedValueException("Invalid extra.ogspy.$field metadata.");
                }
                $mod[$field] = trim($mod[$field]);
            }
            if (array_key_exists('version', $mod)) {
                throw new UnexpectedValueException('Module version must be at composer.json.version.');
            }
            $version = $composer['version'] ?? null;
            if (!is_string($version) || trim($version) === '') {
                throw new UnexpectedValueException('Invalid composer.json.version metadata.');
            }
            $mod['version'] = trim($version);
            foreach (['active', 'admin_only'] as $field) {
                if (!in_array($mod[$field] ?? null, [true, false, 0, 1, '0', '1'], true)) {
                    throw new UnexpectedValueException("Invalid extra.ogspy.$field metadata.");
                }
                $mod[$field] = (int)$mod[$field];
            }
        } else {
            throw new UnexpectedValueException('Module composer.json has no extra.ogspy metadata.');
        }
    }
    if ($mod === null) {
        $lines = is_file($versionFile) ? file($versionFile) : false;
        if ($lines === false || !isset($lines[3]) || trim($lines[3]) === '') {
            throw new UnexpectedValueException('Module has no valid composer.json or version.txt.');
        }
        return [
            'version' => trim($lines[1] ?? ''),
            'requires_ogspy' => trim($lines[3]),
        ];
    }

    if ($mod['root'] !== ($expectedRoot ?? basename($directory)) || basename($mod['link']) !== $mod['link']
        || !is_file($directory . '/' . $mod['link'])) {
        throw new UnexpectedValueException('Module manifest root or entrypoint does not match the extracted files.');
    }

    return $mod;
}
