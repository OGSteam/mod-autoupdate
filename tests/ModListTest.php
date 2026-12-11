<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/mod_list.php';

final class ModListTest extends TestCase
{
    public function testRepositoryMapOnlyTrustsOgsteamModuleNamingConvention(): void
    {
        $repositories = autoupdateMapRepositories([
            [
                'name' => 'mod-production',
                'url' => 'https://api.github.com/repos/attacker/mod-production',
                'description' => 'Production module',
            ],
            ['name' => 'production'],
            ['name' => 'mod-../config'],
            ['name' => 'other-tool'],
            ['name' => 'ogspy'],
        ]);

        self::assertSame([
            [
                'nom' => 'production',
                'description' => 'Production module',
                'resource_uri' => 'https://api.github.com/repos/OGSteam/mod-production',
                'owner' => 'OGSteam',
            ],
            [
                'nom' => 'ogspy',
                'description' => '',
                'resource_uri' => 'https://api.github.com/repos/OGSteam/ogspy',
                'owner' => 'OGSteam',
            ],
        ], $repositories);
    }

    public function testSelectRepositoryVersionsFindsHighestStableAndPrerelease(): void
    {
        $versions = autoupdateSelectRepositoryVersions([
            ['tag_name' => '3.0.0-beta.1', 'prerelease' => true],
            ['tag_name' => '2.1.0', 'prerelease' => false],
            ['tag_name' => '3.0.0-beta.2', 'prerelease' => true],
            ['tag_name' => '2.0.0', 'prerelease' => false],
            ['unexpected' => 'entry'],
        ]);

        self::assertSame('2.1.0', $versions['release']);
        self::assertSame('3.0.0-beta.2', $versions['beta']);
    }

    public function testSelectRepositoryVersionsHidesOlderPrerelease(): void
    {
        $versions = autoupdateSelectRepositoryVersions([
            ['tag_name' => '3.0.0', 'prerelease' => false],
            ['tag_name' => '2.9.0-beta.1', 'prerelease' => true],
        ]);

        self::assertSame('3.0.0', $versions['release']);
        self::assertNull($versions['beta']);
    }

    public function testEmptyReleaseListHasNoAvailableVersion(): void
    {
        self::assertSame(['release' => '', 'beta' => ''], autoupdateSelectRepositoryVersions([]));
    }

    public function testUnorderedReleasesSelectHighestVersionInEachChannel(): void
    {
        self::assertSame(
            ['release' => '2.0.0', 'beta' => '2.1.0-beta.2'],
            autoupdateSelectRepositoryVersions([
                ['tag_name' => '2.1.0-beta.1', 'prerelease' => true],
                ['tag_name' => '2.0.0', 'prerelease' => false],
                ['tag_name' => '2.1.0-beta.2', 'prerelease' => true],
                ['tag_name' => '1.0.0', 'prerelease' => false],
            ])
        );
    }
}
