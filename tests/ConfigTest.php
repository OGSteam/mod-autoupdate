<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../core/Config.php';

final class ConfigTest extends TestCase
{
    public function testMigrationAddsOnlyMissingDefaults(): void
    {
        $options = ['CYCLEMAJ' => '48', 'MAJ_BETA' => '1', 'CUSTOM_OPTION' => 'preserved'];

        $added = autoupdateEnsureConfigDefaults(
            static fn(string $name): mixed => $options[$name] ?? [],
            static function (string $name, string $value) use (&$options): void {
                $options[$name] = $value;
            }
        );

        self::assertSame(['MAJ_ALPHA', 'LAST_REPO_LIST'], $added);
        self::assertSame('48', $options['CYCLEMAJ']);
        self::assertSame('1', $options['MAJ_BETA']);
        self::assertSame('preserved', $options['CUSTOM_OPTION']);
        self::assertSame('0', $options['MAJ_ALPHA']);
        self::assertSame('0', $options['LAST_REPO_LIST']);
    }

    public function testFreshConfigurationReceivesEveryDefault(): void
    {
        $options = [];
        $added = autoupdateEnsureConfigDefaults(
            static fn(): array => [],
            static function (string $name, string $value) use (&$options): void {
                $options[$name] = $value;
            }
        );

        self::assertSame(array_keys(AUTOUPDATE_CONFIG_DEFAULTS), $added);
        self::assertSame(AUTOUPDATE_CONFIG_DEFAULTS, $options);
    }

    public function testLegacyTokenIsRemovedWithoutExposingItsValue(): void
    {
        $deleted = [];
        $removed = autoupdateRemoveLegacySecret(
            static fn(): string => 'secret',
            static function (string $name) use (&$deleted): void {
                $deleted[] = $name;
            }
        );

        self::assertTrue($removed);
        self::assertSame([AUTOUPDATE_LEGACY_SECRET_OPTION], $deleted);
    }

    public function testMissingLegacyTokenNeedsNoDeletion(): void
    {
        $deleteCalled = false;
        self::assertFalse(autoupdateRemoveLegacySecret(
            static fn(): array => [],
            static function () use (&$deleteCalled): void {
                $deleteCalled = true;
            }
        ));
        self::assertFalse($deleteCalled);
    }

    public function testValidConfigurationIsNormalized(): void
    {
        self::assertSame([
            'values' => ['CYCLEMAJ' => '24', 'MAJ_BETA' => '1'],
            'errors' => [],
        ], autoupdateValidateConfigInput(['cycle' => '024', 'majbeta' => '1']));
    }

    /** @return iterable<string, array{array<string, mixed>, array<int, string>}> */
    public static function invalidConfigurationProvider(): iterable
    {
        yield 'missing values' => [[], ['cycle_invalid', 'beta_invalid']];
        yield 'zero duration' => [['cycle' => '0', 'majbeta' => '0'], ['cycle_out_of_range']];
        yield 'duration above maximum' => [['cycle' => '169', 'majbeta' => '1'], ['cycle_out_of_range']];
        yield 'decimal duration' => [['cycle' => '1.5', 'majbeta' => '0'], ['cycle_invalid']];
        yield 'boolean is strict' => [['cycle' => '24', 'majbeta' => 'yes'], ['beta_invalid']];
        yield 'arrays are rejected' => [['cycle' => [], 'majbeta' => []], ['cycle_invalid', 'beta_invalid']];
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfigurationIsRejected(array $input, array $expectedErrors): void
    {
        self::assertSame($expectedErrors, autoupdateValidateConfigInput($input)['errors']);
    }

    public function testEveryValidationErrorHasAnExplicitMessage(): void
    {
        foreach (['cycle_invalid', 'cycle_out_of_range', 'beta_invalid', 'invalid_token', 'unexpected'] as $error) {
            self::assertNotSame('', autoupdateConfigErrorMessage($error, []));
        }
    }
}
