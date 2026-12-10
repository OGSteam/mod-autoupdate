<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/mod_list.php';

final class ModListTest extends TestCase
{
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
}
