<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../core/UpgradeRequest.php';

final class UpgradeRequestTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['log'], $GLOBALS['user_data']);
    }

    public function testAdminCanSubmitModuleUpdate(): void
    {
        $denial = autoupdateValidateUpgradeExecution(
            ['admin' => 1, 'coadmin' => 0],
            'POST',
            ['mod' => 'production', 'tag' => 'release', 'confirmed' => 'yes', 'token' => 'valid'],
            'mod',
            ['production'],
            static fn(string $token): bool => $token === 'valid'
        );

        self::assertNull($denial);
    }

    public function testCoadminCanSubmitModuleUpdate(): void
    {
        $denial = autoupdateValidateUpgradeExecution(
            ['admin' => 0, 'coadmin' => 1],
            'POST',
            ['mod' => 'production', 'tag' => 'beta', 'confirmed' => 'yes', 'token' => 'valid'],
            'mod',
            ['production'],
            static fn(): bool => true
        );

        self::assertNull($denial);
    }

    public function testCoadminCannotUpdateOgspy(): void
    {
        $denial = autoupdateValidateUpgradeExecution(
            ['admin' => 0, 'coadmin' => 1],
            'POST',
            ['tool' => 'ogspy', 'tag' => 'release', 'confirmed' => 'yes', 'token' => 'valid'],
            'tool',
            ['ogspy'],
            static fn(): bool => true
        );

        self::assertSame('access_denied', $denial);
    }

    public function testGetCannotExecuteUpdateAndDoesNotConsumeToken(): void
    {
        $tokenWasChecked = false;
        $denial = autoupdateValidateUpgradeExecution(
            ['admin' => 1],
            'GET',
            ['mod' => 'production', 'tag' => 'release', 'confirmed' => 'yes', 'token' => 'valid'],
            'mod',
            ['production'],
            static function () use (&$tokenWasChecked): bool {
                $tokenWasChecked = true;
                return true;
            }
        );

        self::assertSame('not_post', $denial);
        self::assertFalse($tokenWasChecked);
    }

    public function testMissingOrInvalidTokenIsRejected(): void
    {
        $baseInput = ['mod' => 'production', 'tag' => 'release', 'confirmed' => 'yes'];

        self::assertSame('invalid_token', autoupdateValidateUpgradeExecution(
            ['admin' => 1],
            'POST',
            $baseInput,
            'mod',
            ['production'],
            static fn(): bool => true
        ));

        self::assertSame('invalid_token', autoupdateValidateUpgradeExecution(
            ['admin' => 1],
            'POST',
            $baseInput + ['token' => 'bad'],
            'mod',
            ['production'],
            static fn(): bool => false
        ));
    }

    public function testUnknownTagIsRejectedBeforeTokenValidation(): void
    {
        $tokenWasChecked = false;
        $denial = autoupdateValidateUpgradeExecution(
            ['admin' => 1],
            'POST',
            ['mod' => 'production', 'tag' => 'nightly', 'confirmed' => 'yes', 'token' => 'valid'],
            'mod',
            ['production'],
            static function () use (&$tokenWasChecked): bool {
                $tokenWasChecked = true;
                return true;
            }
        );

        self::assertSame('invalid_tag', $denial);
        self::assertFalse($tokenWasChecked);
    }

    public function testUnknownAndUnsafeIdentifiersAreRejected(): void
    {
        foreach (['unknown', '../production', 'production/../../config'] as $identifier) {
            self::assertSame('invalid_identifier', autoupdateValidateUpgradeSelection(
                ['admin' => 1],
                ['mod' => $identifier, 'tag' => 'release'],
                'mod',
                ['production']
            ));
        }
    }

    public function testConfirmationIsRequired(): void
    {
        self::assertSame('invalid_confirm', autoupdateValidateUpgradeExecution(
            ['admin' => 1],
            'POST',
            ['tool' => 'ogspy', 'tag' => 'release', 'token' => 'valid'],
            'tool',
            ['ogspy'],
            static fn(): bool => true
        ));
    }

    public function testAnonymousUserAndUnknownKindAreRejected(): void
    {
        self::assertSame('access_denied', autoupdateValidateUpgradeShape(
            [],
            ['mod' => 'production', 'tag' => 'release'],
            'mod'
        ));

        self::assertSame('invalid_kind', autoupdateValidateUpgradeShape(
            ['admin' => 1],
            ['plugin' => 'production', 'tag' => 'release'],
            'plugin'
        ));
    }

    public function testValidSelectionIsAccepted(): void
    {
        self::assertNull(autoupdateValidateUpgradeSelection(
            ['admin' => 1],
            ['tool' => 'ogspy', 'tag' => 'release'],
            'tool',
            ['ogspy']
        ));
    }

    public function testResolverReturnsTheCanonicalTrustedValue(): void
    {
        $trustedIdentifier = implode('', ['pro', 'duction']);
        $requestedIdentifier = substr(' production', 1);

        $resolved = autoupdateResolveTrustedIdentifier(
            $requestedIdentifier,
            [$trustedIdentifier]
        );

        self::assertSame($trustedIdentifier, $resolved);
        self::assertNull(autoupdateResolveTrustedIdentifier('../production', [$trustedIdentifier]));
        self::assertNull(autoupdateResolveTrustedIdentifier([], [$trustedIdentifier]));
    }

    public function testEveryDenialHasAControlledMessage(): void
    {
        $denials = [
            'access_denied',
            'not_post',
            'invalid_confirm',
            'invalid_token',
            'invalid_tag',
            'invalid_identifier',
            'invalid_kind',
            'unexpected',
        ];

        foreach ($denials as $denial) {
            self::assertNotSame('', autoupdateUpgradeDenialMessage($denial));
        }
    }

    public function testErrorOutputIsEscaped(): void
    {
        ob_start();
        autoupdateDisplayUpgradeError('<script>alert(1)</script>');
        $output = ob_get_clean();

        self::assertSame(
            '<p class="og-error">&lt;script&gt;alert(1)&lt;/script&gt;</p>',
            $output
        );
    }

    public function testDenialLogContainsSafeRequestContext(): void
    {
        $logger = new class {
            /** @var array<string, mixed> */
            public array $context = [];

            /** @param array<string, mixed> $context */
            public function warning(string $message, array $context): void
            {
                $this->context = $context + ['message' => $message];
            }
        };
        $GLOBALS['log'] = $logger;
        $GLOBALS['user_data'] = ['id' => 42];
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        autoupdateLogUpgradeDenial('invalid_identifier', 'mod', ['unsafe']);

        self::assertSame('Autoupdate request denied', $logger->context['message']);
        self::assertSame('invalid_identifier', $logger->context['reason']);
        self::assertSame('array', $logger->context['identifier']);
        self::assertSame(42, $logger->context['user_id']);
        self::assertSame('127.0.0.1', $logger->context['ip']);
    }
}
