<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/SelfUpdate.php';

final class SelfUpdateTest extends TestCase
{
    public function testStableAutoupdateReleaseBlocksOtherTargets(): void
    {
        $required = autoupdateRequiredSelfUpdateVersion('3.2.6', [
            'release' => '3.2.7',
            'beta' => '3.3.0-beta.1',
        ]);

        self::assertSame('3.2.7', $required);
        self::assertTrue(autoupdateBlockedBySelfUpdate($required, 'ogspy'));
        self::assertTrue(autoupdateBlockedBySelfUpdate($required, 'xtense'));
        self::assertFalse(autoupdateBlockedBySelfUpdate($required, 'autoupdate'));
    }

    public function testBetaOrUnavailableReleaseDoesNotBlockUpdates(): void
    {
        self::assertNull(autoupdateRequiredSelfUpdateVersion('3.2.6', [
            'release' => '3.2.6',
            'beta' => '3.3.0-beta.1',
        ]));
        self::assertNull(autoupdateRequiredSelfUpdateVersion('3.2.6', '-1'));
        self::assertNull(autoupdateRequiredSelfUpdateVersion(null, ['release' => '3.2.7']));
        self::assertFalse(autoupdateBlockedBySelfUpdate(null, 'ogspy'));
    }

    public function testNoticeOffersOnlyAutoupdateUpgradeLink(): void
    {
        ob_start();
        autoupdateDisplaySelfUpdateRequired('3.2.7', [
            'autoupdate_self_update_required' => 'Update required.',
            'autoupdate_self_update_action' => 'Update Autoupdate to',
        ]);
        $notice = ob_get_clean();

        self::assertStringContainsString('mod=autoupdate&amp;tag=release', $notice);
        self::assertStringContainsString('Update Autoupdate to 3.2.7', $notice);
    }
}
