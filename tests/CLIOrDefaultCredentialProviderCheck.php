<?php

// Checks for CLIOrDefaultCredentialProvider: CLI profile selection (same order
// as the ve CLI) with fallback to the default credential chain.

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Common/autoload.php';

use Volcengine\Common\ApiException;
use Volcengine\Common\Auth\Providers\CLIOrDefaultCredentialProvider;

const CONFIG_DIR_NAME = '.volcengine';
const ENV_CONFIG_FILE = 'VOLCENGINE_CLI_CONFIG_FILE';
const ENV_PROFILE_1 = 'VOLCENGINE_PROFILE';
const ENV_PROFILE_2 = 'VOLCSTACK_PROFILE';
const ENV_DISABLE = 'VOLCENGINE_DISABLE_DEFAULT_CREDENTIALS';
const ENV_AK = 'VOLCENGINE_ACCESS_KEY';
const ENV_SK = 'VOLCENGINE_SECRET_KEY';

// Every environment variable that can influence the checks.
$isolatedEnv = [
    ENV_CONFIG_FILE, ENV_PROFILE_1, ENV_PROFILE_2, ENV_DISABLE,
    'VOLCENGINE_ACCESS_KEY', 'VOLCSTACK_ACCESS_KEY_ID', 'VOLCSTACK_ACCESS_KEY',
    'VOLCENGINE_SECRET_KEY', 'VOLCSTACK_SECRET_ACCESS_KEY', 'VOLCSTACK_SECRET_KEY',
    'VOLCENGINE_SESSION_TOKEN', 'VOLCSTACK_SESSION_TOKEN',
    'VOLCENGINE_OIDC_ROLE_TRN', 'VOLCENGINE_OIDC_TOKEN_FILE',
];

function fail($label, $detail)
{
    fwrite(STDERR, $label . ' failed: ' . $detail . PHP_EOL);
    exit(1);
}

function assert_same($expected, $actual, $label)
{
    if ($expected !== $actual) {
        fail($label, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_throws($expectedMessage, callable $fn, $label, $exact = false)
{
    try {
        $fn();
    } catch (ApiException $e) {
        $ok = $exact ? $e->getMessage() === $expectedMessage : strpos($e->getMessage(), $expectedMessage) !== false;
        if (!$ok) {
            fail($label, 'unexpected message: ' . $e->getMessage());
        }
        return;
    }
    fail($label, 'expected ApiException');
}

function clear_env(array $names)
{
    foreach ($names as $name) {
        putenv($name);
    }
}

function make_temp_dir()
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cli_or_default_' . md5(uniqid('', true));
    mkdir($dir, 0700, true);
    return $dir;
}

function remove_tree($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        is_dir($path) ? remove_tree($path) : unlink($path);
    }
    rmdir($dir);
}

function ak_profile($ak)
{
    return ['mode' => 'ak', 'access-key' => $ak, 'secret-key' => 'SK_' . $ak];
}

function write_config($root, $config)
{
    $path = $root . DIRECTORY_SEPARATOR . 'config.json';
    file_put_contents($path, is_string($config) ? $config : json_encode($config));
    return $path;
}

/** Sets env AK/SK so the default chain resolves without network access. */
function set_env_credentials()
{
    putenv(ENV_AK . '=AK_FROM_ENV');
    putenv(ENV_SK . '=SK_FROM_ENV');
}

function assert_profile(CLIOrDefaultCredentialProvider $p, $name, $source, $ak, $label)
{
    assert_same($name, $p->getProfileName(), $label . ' profile name');
    assert_same($source, $p->getSource(), $label . ' source');
    assert_same(false, $p->usesDefaultChain(), $label . ' usesDefaultChain');
    $creds = $p->getCredentials();
    assert_same($ak, $creds['AccessKeyId'], $label . ' AccessKeyId');
    assert_same('CLIConfigCredentialProvider', $creds['ProviderName'], $label . ' ProviderName');
}

function assert_default_chain(CLIOrDefaultCredentialProvider $p, $label)
{
    assert_same(null, $p->getProfileName(), $label . ' profile name');
    assert_same('default-chain', $p->getSource(), $label . ' source');
    assert_same(true, $p->usesDefaultChain(), $label . ' usesDefaultChain');
    $creds = $p->getCredentials();
    assert_same('AK_FROM_ENV', $creds['AccessKeyId'], $label . ' AccessKeyId from default chain');
}

$checks = [];

$checks['explicit profile is used (trimmed) and wins over current/env'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => [
        'cur' => ak_profile('AK_CUR'), 'prod' => ak_profile('AK_PROD'), 'envp' => ak_profile('AK_ENVP'),
    ]]);
    putenv(ENV_PROFILE_1 . '=envp');
    assert_profile(new CLIOrDefaultCredentialProvider("  prod\t", $path), 'prod', 'explicit', 'AK_PROD', 'explicit');
};

$checks['explicit profile not found throws'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_CUR')]]);
    assert_throws("profile 'missing' not found in config file.", function () use ($path) {
        new CLIOrDefaultCredentialProvider(' missing ', $path);
    }, 'explicit missing', true);
};

$checks['explicit profile without config file throws'] = function ($root) {
    set_env_credentials();
    assert_throws("profile 'prod' not found in config file.", function () use ($root) {
        new CLIOrDefaultCredentialProvider('prod', $root . '/absent.json');
    }, 'explicit without config', true);
};

$checks['blank explicit profile is ignored'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_CUR')]]);
    assert_profile(new CLIOrDefaultCredentialProvider('   ', $path), 'cur', 'current', 'AK_CUR', 'blank explicit');
};

$checks['current is used before profile env vars'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => [
        'cur' => ak_profile('AK_CUR'), 'envp' => ak_profile('AK_ENVP'),
    ]]);
    putenv(ENV_PROFILE_1 . '=envp');
    putenv(ENV_PROFILE_2 . '=envp');
    assert_profile(new CLIOrDefaultCredentialProvider(null, $path), 'cur', 'current', 'AK_CUR', 'current');
};

$checks['profile env vars in CLI order'] = function ($root) {
    $path = write_config($root, ['profiles' => ['a' => ak_profile('AK_A'), 'b' => ak_profile('AK_B')]]);
    putenv(ENV_PROFILE_1 . '=a');
    putenv(ENV_PROFILE_2 . '=b');
    assert_profile(new CLIOrDefaultCredentialProvider(null, $path), 'a', 'env:' . ENV_PROFILE_1, 'AK_A', 'first env');
    putenv(ENV_PROFILE_1);
    assert_profile(new CLIOrDefaultCredentialProvider(null, $path), 'b', 'env:' . ENV_PROFILE_2, 'AK_B', 'second env');
    // An empty `current` is skipped.
    $path = write_config($root, ['current' => '', 'profiles' => ['b' => ak_profile('AK_B')]]);
    assert_profile(new CLIOrDefaultCredentialProvider(null, $path), 'b', 'env:' . ENV_PROFILE_2, 'AK_B', 'empty current');
};

$checks['missing current profile falls back to default chain (env profile not consulted)'] = function ($root) {
    $path = write_config($root, ['current' => 'gone', 'profiles' => ['envp' => ak_profile('AK_ENVP')]]);
    putenv(ENV_PROFILE_1 . '=envp');
    set_env_credentials();
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), 'missing current');
};

$checks['missing env profile falls back to default chain'] = function ($root) {
    $path = write_config($root, ['profiles' => ['other' => ak_profile('AK_OTHER')]]);
    putenv(ENV_PROFILE_1 . '=gone');
    set_env_credentials();
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), 'missing env profile');
};

$checks['env AK/SK do not override a selected profile'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_CUR')]]);
    set_env_credentials();
    assert_profile(new CLIOrDefaultCredentialProvider(null, $path), 'cur', 'current', 'AK_CUR', 'env AK/SK + current');
    assert_profile(new CLIOrDefaultCredentialProvider('cur', $path), 'cur', 'explicit', 'AK_CUR', 'env AK/SK + explicit');
};

$checks['disable flag blocks only the default chain'] = function ($root) {
    set_env_credentials();
    $path = write_config($root, ['profiles' => ['cur' => ak_profile('AK_CUR')]]);
    putenv(ENV_DISABLE . '=true');
    assert_throws('default credential chain is disabled (' . ENV_DISABLE . '=true)', function () use ($path) {
        new CLIOrDefaultCredentialProvider(null, $path);
    }, 'disabled chain');
    // A selected profile is still used.
    $withCurrent = write_config($root, ['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_CUR')]]);
    assert_profile(new CLIOrDefaultCredentialProvider(null, $withCurrent), 'cur', 'current', 'AK_CUR', 'disabled + profile');
    // Only the exact value "true" disables the chain, as in the CLI.
    $path = write_config($root, ['profiles' => ['cur' => ak_profile('AK_CUR')]]);
    putenv(ENV_DISABLE . '=TRUE');
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), 'disable flag TRUE');
};

$checks['missing config file uses default chain'] = function ($root) {
    set_env_credentials();
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $root . '/absent.json'), 'no config');
    putenv(ENV_DISABLE . '=true');
    assert_throws('default credential chain is disabled', function () use ($root) {
        new CLIOrDefaultCredentialProvider(null, $root . '/absent.json');
    }, 'no config + disabled');
};

$checks['malformed config is treated as no config'] = function ($root) {
    set_env_credentials();
    $cases = [
        'invalid JSON' => '{"current": "cur", "profiles": {',
        'empty file' => '',
        'top-level array' => '[]',
        'current not a string' => '{"current": 1, "profiles": {"cur": {"mode": "ak", "access-key": "AK", "secret-key": "SK"}}}',
        'profiles not an object' => '{"current": "cur", "profiles": []}',
        'profile entry not an object' => '{"current": "cur", "profiles": {"cur": {"mode": "ak", "access-key": "AK", "secret-key": "SK"}, "bad": 1}}',
    ];
    foreach ($cases as $label => $content) {
        $path = write_config($root, $content);
        assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), $label);
        assert_throws("profile 'cur' not found in config file.", function () use ($path) {
            new CLIOrDefaultCredentialProvider('cur', $path);
        }, $label . ' explicit', true);
    }
    // JSON null is an empty config; a null profile entry does not exist.
    $path = write_config($root, 'null');
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), 'null config');
    $path = write_config($root, '{"current": "cur", "profiles": {"cur": null}}');
    assert_default_chain(new CLIOrDefaultCredentialProvider(null, $path), 'null profile entry');
};

$checks['config path from env var and HOME'] = function ($root) {
    $envPath = write_config($root, ['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_ENV_FILE')]]);
    putenv(ENV_CONFIG_FILE . '=' . $envPath);
    assert_profile(new CLIOrDefaultCredentialProvider(), 'cur', 'current', 'AK_ENV_FILE', 'config env var');
    putenv(ENV_CONFIG_FILE);

    $home = $root . DIRECTORY_SEPARATOR . 'home';
    mkdir($home . DIRECTORY_SEPARATOR . CONFIG_DIR_NAME, 0700, true);
    file_put_contents(
        $home . DIRECTORY_SEPARATOR . CONFIG_DIR_NAME . DIRECTORY_SEPARATOR . 'config.json',
        json_encode(['current' => 'cur', 'profiles' => ['cur' => ak_profile('AK_HOME')]])
    );
    $savedHome = isset($_SERVER['HOME']) ? $_SERVER['HOME'] : null;
    $_SERVER['HOME'] = $home;
    try {
        assert_profile(new CLIOrDefaultCredentialProvider(), 'cur', 'current', 'AK_HOME', 'config in HOME');
    } finally {
        if ($savedHome === null) {
            unset($_SERVER['HOME']);
        } else {
            $_SERVER['HOME'] = $savedHome;
        }
    }
};

$checks['selection is eager and nothing is written'] = function ($root) {
    $path = write_config($root, ['current' => 'cur', 'profiles' => [
        'cur' => ak_profile('AK_CUR'), 'next' => ak_profile('AK_NEXT'),
    ]]);
    $before = file_get_contents($path);
    $provider = new CLIOrDefaultCredentialProvider(null, $path);
    // Switching `current` after construction does not change the selection.
    write_config($root, ['current' => 'next', 'profiles' => [
        'cur' => ak_profile('AK_CUR'), 'next' => ak_profile('AK_NEXT'),
    ]]);
    assert_profile($provider, 'cur', 'current', 'AK_CUR', 'eager selection');
    file_put_contents($path, $before);
    (new CLIOrDefaultCredentialProvider(null, $path))->getCredentials();
    assert_same($before, file_get_contents($path), 'config unchanged');
    assert_same(['config.json'], array_values(array_diff(scandir($root), ['.', '..'])), 'no file written');
};

foreach ($checks as $name => $fn) {
    clear_env($isolatedEnv);
    $root = make_temp_dir();
    try {
        $fn($root);
    } finally {
        remove_tree($root);
        clear_env($isolatedEnv);
    }
    echo "  ok  {$name}" . PHP_EOL;
}

echo "CLIOrDefaultCredentialProvider check passed." . PHP_EOL;
