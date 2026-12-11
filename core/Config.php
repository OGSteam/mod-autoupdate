<?php

const AUTOUPDATE_CONFIG_DEFAULTS = [
    'CYCLEMAJ' => '24',
    'MAJ_ALPHA' => '0',
    'MAJ_BETA' => '0',
    'LAST_REPO_LIST' => '0',
];
const AUTOUPDATE_CYCLE_MIN_HOURS = 1;
const AUTOUPDATE_CYCLE_MAX_HOURS = 168;
const AUTOUPDATE_LEGACY_SECRET_OPTION = 'GITHUBTOKEN';

/**
 * Add missing configuration values without overwriting existing settings.
 *
 * @param callable(string): mixed $getOption
 * @param callable(string, string): void $setOption
 * @return array<int, string> Added option names
 */
function autoupdateEnsureConfigDefaults(callable $getOption, callable $setOption): array
{
    $addedOptions = [];
    foreach (AUTOUPDATE_CONFIG_DEFAULTS as $name => $defaultValue) {
        if (is_array($getOption($name))) {
            $setOption($name, $defaultValue);
            $addedOptions[] = $name;
        }
    }

    return $addedOptions;
}

/**
 * Remove the obsolete GitHub token left by versions that used authenticated requests.
 *
 * @param callable(string): mixed $getOption
 * @param callable(string): void $deleteOption
 */
function autoupdateRemoveLegacySecret(callable $getOption, callable $deleteOption): bool
{
    if (is_array($getOption(AUTOUPDATE_LEGACY_SECRET_OPTION))) {
        return false;
    }

    $deleteOption(AUTOUPDATE_LEGACY_SECRET_OPTION);
    return true;
}

/**
 * @param array<string, mixed> $input
 * @return array{values: array{CYCLEMAJ?: string, MAJ_BETA?: string}, errors: array<int, string>}
 */
function autoupdateValidateConfigInput(array $input): array
{
    $values = [];
    $errors = [];
    $cycle = $input['cycle'] ?? null;
    $beta = $input['majbeta'] ?? null;

    if (!is_string($cycle) || preg_match('/^[0-9]{1,3}$/D', $cycle) !== 1) {
        $errors[] = 'cycle_invalid';
    } else {
        $cycleHours = (int)$cycle;
        if ($cycleHours < AUTOUPDATE_CYCLE_MIN_HOURS || $cycleHours > AUTOUPDATE_CYCLE_MAX_HOURS) {
            $errors[] = 'cycle_out_of_range';
        } else {
            $values['CYCLEMAJ'] = (string)$cycleHours;
        }
    }

    if (!is_string($beta) || !in_array($beta, ['0', '1'], true)) {
        $errors[] = 'beta_invalid';
    } else {
        $values['MAJ_BETA'] = $beta;
    }

    return ['values' => $values, 'errors' => $errors];
}

function autoupdateConfigErrorMessage(string $error, array $lang): string
{
    return match ($error) {
        'cycle_invalid' => $lang['autoupdate_admin_error_cycle_invalid']
            ?? 'The update frequency must be a whole number of hours.',
        'cycle_out_of_range' => sprintf(
            $lang['autoupdate_admin_error_cycle_range']
                ?? 'The update frequency must be between %d and %d hours.',
            AUTOUPDATE_CYCLE_MIN_HOURS,
            AUTOUPDATE_CYCLE_MAX_HOURS
        ),
        'beta_invalid' => $lang['autoupdate_admin_error_beta']
            ?? 'The beta setting must be either yes or no.',
        'invalid_token' => $lang['autoupdate_admin_error_token']
            ?? 'The security token is invalid or expired.',
        default => $lang['autoupdate_admin_error_generic']
            ?? 'The configuration could not be saved.',
    };
}
