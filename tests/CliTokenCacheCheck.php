<?php

// Checks for the CLI credential shared token cache protocol (console-login / sso).

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Common/autoload.php';

use Volcengine\Common\Auth\Providers\CLIConfigCredentialProvider;
use Volcengine\Common\Auth\Providers\CliTokenCacheStore;
use Volcengine\Common\Auth\Providers\SsoCredentialProvider;

const LOGIN_SESSION = 'trn:iam::1:user/check';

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

function assert_true($cond, $label)
{
    if (!$cond) {
        fail($label, 'condition is false');
    }
}

function set_private_property($object, $property, $value)
{
    $ref = new \ReflectionObject($object);
    while (!$ref->hasProperty($property)) {
        $ref = $ref->getParentClass();
    }
    $prop = $ref->getProperty($property);
    $prop->setAccessible(true);
    $prop->setValue($object, $value);
}

function get_private_property($object, $property)
{
    $ref = new \ReflectionObject($object);
    $prop = $ref->getProperty($property);
    $prop->setAccessible(true);
    return $prop->getValue($object);
}

function find_free_port()
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket === false) {
        throw new \RuntimeException("failed to allocate port: {$errstr}");
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    $parts = explode(':', $name);
    return (int) end($parts);
}

function wait_for_server($url)
{
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline) {
        $context = stream_context_create(['http' => ['timeout' => 0.2]]);
        @file_get_contents($url, false, $context);
        if (isset($http_response_header)) {
            return;
        }
        usleep(100000);
    }
    throw new \RuntimeException('mock server did not start');
}

function make_temp_dir($prefix)
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(openssl_random_pseudo_bytes(6));
    mkdir($dir, 0700, true);
    return $dir;
}

function remove_tree($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0700);
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && !is_link($path)) {
            remove_tree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function dir_entries($dir)
{
    return array_values(array_diff(scandir($dir), ['.', '..']));
}

class OAuthMock
{
    public $stateDir;
    public $endpoint;
    private $process;

    public function __construct()
    {
        $this->stateDir = make_temp_dir('cli_oauth_state_');
        $port = find_free_port();
        $cmd = sprintf(
            '%s -S 127.0.0.1:%d %s',
            escapeshellarg(PHP_BINARY),
            $port,
            escapeshellarg(__DIR__ . '/fixtures/cli_oauth_server.php')
        );
        $env = array_merge($_ENV, ['PATH' => getenv('PATH'), 'CLI_OAUTH_STATE_DIR' => $this->stateDir]);
        $spec = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $this->process = proc_open($cmd, $spec, $pipes, __DIR__, $env);
        $this->endpoint = 'http://127.0.0.1:' . $port;
        wait_for_server($this->endpoint . '/health');
    }

    public function calls()
    {
        $file = $this->stateDir . '/count';
        return file_exists($file) ? (int) file_get_contents($file) : 0;
    }

    public function reset()
    {
        @unlink($this->stateDir . '/count');
        @unlink($this->stateDir . '/control.json');
    }

    public function control(array $control)
    {
        file_put_contents($this->stateDir . '/control.json', json_encode($control));
    }

    public function stop()
    {
        proc_terminate($this->process);
        proc_close($this->process);
        remove_tree($this->stateDir);
    }
}

/**
 * Creates a CLI config dir with a console-login profile and an expired cache.
 *
 * @return array [configPath, cachePath, cacheContent]
 */
function setup_console_login($root, $endpoint)
{
    $configPath = $root . '/config.json';
    file_put_contents($configPath, json_encode([
        'current' => 'p',
        'profiles' => ['p' => ['mode' => 'console-login', 'login-session' => LOGIN_SESSION]],
    ]));
    $cacheDir = $root . '/login/cache';
    mkdir($cacheDir, 0700, true);
    $cachePath = CliTokenCacheStore::loginTokenCachePath($cacheDir, LOGIN_SESSION);
    $content = '{
  "login_session": "' . LOGIN_SESSION . '",
  "access_token": {"access_key_id": "AK_OLD", "secret_access_key": "SK_OLD", "session_token": "TOKEN_OLD"},
  "refresh_token": "RT0",
  "id_token": "IDT",
  "scope": "scope",
  "client_id": "client",
  "endpoint_url": "' . $endpoint . '",
  "issued_at": "' . gmdate('Y-m-d\TH:i:s\Z', time() - 3600) . '",
  "expires_in": 900,
  "token_type": "Bearer",
  "x_unknown": {"n": 12345678901234567890, "f": 1.50, "s": "a\"}b"}
}';
    file_put_contents($cachePath, $content);
    chmod($cachePath, 0600);
    return [$configPath, $cachePath, $content];
}

function run_check($name, $fn, OAuthMock $mock)
{
    $root = make_temp_dir('cli_cache_check_');
    $mock->reset();
    try {
        $fn($root, $mock);
    } finally {
        remove_tree($root);
    }
    echo "  ok  {$name}" . PHP_EOL;
}

function check_json_helpers()
{
    $text = "{\n  \"a\" : 1 ,\"b\":{\"n\": 12345678901234567890, \"s\": \"x\\\"}]y\"},\n \"c\": [1, {\"d\": null}], \"e\\u00e9\": true}";
    $members = CliTokenCacheStore::parseObject($text);
    assert_same(['a', 'b', 'c', "e\xc3\xa9"], array_keys($members), 'parseObject keys');
    assert_same('{"n": 12345678901234567890, "s": "x\"}]y"}', $members['b'][1], 'parseObject raw value');
    assert_same('"e' . chr(92) . 'u00e9"', $members["e\xc3\xa9"][0], 'parseObject raw key');
    $members['a'][1] = '2';
    $out = CliTokenCacheStore::serializeObject($members);
    assert_true(strpos($out, '12345678901234567890') !== false, 'serializeObject keeps big integer text');
    assert_same(CliTokenCacheStore::parseObject($out)['c'][1], '[1, {"d": null}]', 'serializeObject round trip');
    assert_true(CliTokenCacheStore::rawValueEqual("{ \"x\" :\n 1 }", '{"x":1}'), 'rawValueEqual ignores whitespace');
    assert_true(!CliTokenCacheStore::rawValueEqual('"a b"', '"ab"'), 'rawValueEqual keeps string whitespace');
    assert_true(!CliTokenCacheStore::rawValueEqual('"x"', null), 'rawValueEqual missing key');
    assert_same(null, CliTokenCacheStore::parseObject('[1]'), 'parseObject rejects array');
    assert_same(null, CliTokenCacheStore::parseObject('{"a":'), 'parseObject rejects invalid');
    assert_same([], CliTokenCacheStore::parseObject(' {} '), 'parseObject empty object');
    echo "  ok  json helpers" . PHP_EOL;
}

$checks = [];

$checks['default provider refreshes in memory only'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath, $content) = setup_console_login($root, $mock->endpoint);
    for ($i = 1; $i <= 2; $i++) {
        $creds = (new CLIConfigCredentialProvider(null, $configPath))->getCredentials();
        assert_same('AK_NEW_' . $i, $creds['AccessKeyId'], 'default provider credentials');
    }
    assert_same(2, $mock->calls(), 'default provider refreshes every process');
    assert_same($content, file_get_contents($cachePath), 'default provider leaves cache unchanged');
    assert_same([basename($cachePath)], dir_entries(dirname($cachePath)), 'default provider creates no lock/temp file');
};

$checks['explicit refresh writes back and is reused'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath) = setup_console_login($root, $mock->endpoint);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    $creds = $result->getCredentials();
    assert_same('AK_NEW_1', $creds['AccessKeyId'], 'refresh credentials');
    assert_true($result->isRefreshed() && $result->isPersisted(), 'refresh persisted');
    assert_same(null, $result->getPersistError(), 'refresh persist error');

    $again = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_true(!$again->isRefreshed() && !$again->isPersisted(), 'second refresh reuses cache');
    $creds = (new CLIConfigCredentialProvider(null, $configPath))->getCredentials();
    assert_same('AK_NEW_1', $creds['AccessKeyId'], 'default provider reuses persisted token');
    assert_same(1, $mock->calls(), 'oauth called once');

    $content = file_get_contents($cachePath);
    $members = CliTokenCacheStore::parseObject($content);
    assert_same('"IDT"', $members['id_token'][1], 'id_token preserved');
    assert_same('"RT0"', $members['refresh_token'][1], 'refresh_token kept when not returned');
    assert_same('"scope"', $members['scope'][1], 'scope kept when not returned');
    assert_same(
        '{"n": 12345678901234567890, "f": 1.50, "s": "a\"}b"}',
        $members['x_unknown'][1],
        'unknown field preserved verbatim'
    );
    $decoded = json_decode($content, true);
    assert_true(is_array($decoded['access_token']), 'JSON access_token stored as raw JSON');
    assert_same('AK_NEW_1', $decoded['access_token']['access_key_id'], 'access_token updated');
    assert_same(900, $decoded['expires_in'], 'expires_in updated');
    assert_true(abs(strtotime($decoded['issued_at']) - time()) < 60, 'issued_at updated');
    assert_same(LOGIN_SESSION, $decoded['login_session'], 'login_session kept');
    assert_same('0600', substr(sprintf('%o', fileperms($cachePath)), -4), 'cache permissions');
    assert_same([basename($cachePath)], dir_entries(dirname($cachePath)), 'no lock/temp file left');
};

$checks['returned refresh_token is written back'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath) = setup_console_login($root, $mock->endpoint);
    $mock->control(['refresh_token' => 'RT1']);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_true($result->isPersisted(), 'persisted');
    $decoded = json_decode(file_get_contents($cachePath), true);
    assert_same('RT1', $decoded['refresh_token'], 'refresh_token updated');
};

$checks['console-login invalid_grant asks to run ve login'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath, $content) = setup_console_login($root, $mock->endpoint);
    $calls = [
        'default provider' => function () use ($configPath) {
            (new CLIConfigCredentialProvider(null, $configPath))->getCredentials();
        },
        'refreshCliCredentials' => function () use ($configPath) {
            CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
        },
    ];
    foreach ($calls as $label => $fn) {
        $mock->control(['invalid_grant' => true]);
        try {
            $fn();
            fail("invalid_grant {$label}", 'expected exception');
        } catch (\Volcengine\Common\ApiException $e) {
            assert_same('Volcengine\\Common\\ApiException', get_class($e), "invalid_grant {$label} exception class");
            assert_true(strpos($e->getMessage(), "'ve login'") !== false, "invalid_grant {$label} hint");
            assert_true(strpos($e->getMessage(), 'invalid_grant') !== false, "invalid_grant {$label} underlying error");
        }
    }
    assert_same(2, $mock->calls(), 'invalid_grant oauth calls');
    assert_same($content, file_get_contents($cachePath), 'invalid_grant leaves cache unchanged');
    assert_same([basename($cachePath)], dir_entries(dirname($cachePath)), 'invalid_grant creates no lock/temp file');
};

$checks['pre-rename check requires our lock and an unchanged cache'] = function ($root, OAuthMock $mock) {
    $path = $root . '/c.json';
    $content = '{"access_token": "a"}';
    $ours = json_encode(['token' => 'tok-ours']);
    $reset = function () use ($path, $content, $ours) {
        file_put_contents($path, $content);
        file_put_contents($path . '.lock', $ours);
    };
    $reset();
    assert_true(CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard passes when unchanged');
    unlink($path . '.lock');
    assert_true(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the lock was removed');
    $reset();
    file_put_contents($path . '.lock', json_encode(['token' => 'tok-other']));
    assert_true(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails for a foreign lock');
    $reset();
    unlink($path);
    assert_true(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the cache was removed');
    $reset();
    file_put_contents($path, '{"access_token": "login"}');
    assert_true(!CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, 'tok-ours', $content), 'guard fails when the cache was rewritten');
};

$checks['logout during refresh is not resurrected'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath) = setup_console_login($root, $mock->endpoint);
    $mock->control(['action' => 'remove', 'path' => $cachePath]);
    $provider = CLIConfigCredentialProvider::createPersistent(null, $configPath);
    $creds = $provider->getCredentials();
    assert_same('AK_NEW_1', $creds['AccessKeyId'], 'credentials obtained before logout');
    assert_same(null, $provider->getLastPersistError(), 'logout is not a persist error');
    assert_true(!file_exists($cachePath), 'cache not resurrected');
    assert_same([], dir_entries(dirname($cachePath)), 'no lock/temp file after logout');

    // Renewal must not reuse the in-memory refresh_token.
    $delegate = get_private_property($provider, 'delegate');
    set_private_property($delegate, 'expirationTime', 0);
    try {
        $provider->getCredentials();
        fail('renewal after logout', 'expected exception');
    } catch (\Volcengine\Common\ApiException $e) {
        assert_true(strpos($e->getMessage(), "ve login") !== false, 'renewal after logout asks to run ve login');
    }
    assert_same(1, $mock->calls(), 'no refresh after logout');
};

$checks['cache updated by another process is not overwritten'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath) = setup_console_login($root, $mock->endpoint);
    $newer = '{"login_session": "' . LOGIN_SESSION . '", "access_token": {"access_key_id": "AK_OTHER", "secret_access_key": "S", "session_token": "T"}, '
        . '"refresh_token": "RT_OTHER", "client_id": "client", "endpoint_url": "' . $mock->endpoint . '", "issued_at": "'
        . gmdate('Y-m-d\TH:i:s\Z') . '", "expires_in": 900}';
    $mock->control(['action' => 'save', 'path' => $cachePath, 'content' => $newer]);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_true($result->isRefreshed() && !$result->isPersisted(), 'not persisted');
    assert_same(null, $result->getPersistError(), 'changed cache is not a persist error');
    assert_same($newer, file_get_contents($cachePath), 'newer cache kept');
};

$checks['reformatted but unchanged cache is still written back'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath, $content) = setup_console_login($root, $mock->endpoint);
    // Re-indent without decoding values so the big integer stays intact.
    $reformatted = str_replace(["\n  ", ': ', ', '], [' ', ':', ','], $content);
    assert_true($reformatted !== $content, 'cache reformatted');
    $mock->control(['action' => 'save', 'path' => $cachePath, 'content' => $reformatted]);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_true($result->isPersisted(), 'persisted despite whitespace changes');
};

$checks['fresh lock skips write-back and is kept'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath, $content) = setup_console_login($root, $mock->endpoint);
    $lock = '{"token":"other","pid":1,"host":"h","created_at":"x"}';
    file_put_contents($cachePath . '.lock', $lock);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_same('AK_NEW_1', $result->getCredentials()['AccessKeyId'], 'credentials');
    assert_true(!$result->isPersisted() && $result->getPersistError() === null, 'busy lock skipped silently');
    assert_same($lock, file_get_contents($cachePath . '.lock'), 'foreign lock kept');
    assert_same($content, file_get_contents($cachePath), 'cache unchanged');
};

$checks['stale lock is removed and write-back proceeds'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath) = setup_console_login($root, $mock->endpoint);
    file_put_contents($cachePath . '.lock', '{"token":"dead"}');
    touch($cachePath . '.lock', time() - 60);
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_true($result->isPersisted(), 'persisted after stale lock');
    assert_true(!file_exists($cachePath . '.lock'), 'stale lock removed');
};

$checks['unwritable directory reports persist error'] = function ($root, OAuthMock $mock) {
    list($configPath, $cachePath, $content) = setup_console_login($root, $mock->endpoint);
    chmod(dirname($cachePath), 0500);
    try {
        $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
        assert_same('AK_NEW_1', $result->getCredentials()['AccessKeyId'], 'credentials still usable');
        assert_true(!$result->isPersisted(), 'not persisted');
        assert_true($result->getPersistError() instanceof \Volcengine\Common\ApiException, 'persist error set');

        $provider = CLIConfigCredentialProvider::createPersistent(null, $configPath);
        $provider->getCredentials();
        assert_true($provider->getLastPersistError() !== null, 'getLastPersistError set');
    } finally {
        chmod(dirname($cachePath), 0700);
    }
    assert_same($content, file_get_contents($cachePath), 'cache unchanged');
};

$checks['login save / logout remove clear the lock'] = function ($root, OAuthMock $mock) {
    $path = $root . '/new/cache/x.json';
    mkdir(dirname($path), 0700, true);
    file_put_contents($path . '.lock', '{"token":"other"}');
    CliTokenCacheStore::saveTokenCacheFile($path, '{"a": 12345678901234567890}');
    assert_same('{"a": 12345678901234567890}', file_get_contents($path), 'save writes content');
    assert_true(!file_exists($path . '.lock'), 'save removes lock');
    assert_same('0600', substr(sprintf('%o', fileperms($path)), -4), 'save permissions');

    $other = $root . '/created/dir/y.json';
    CliTokenCacheStore::saveTokenCacheFile($other, '{}');
    assert_same('0700', substr(sprintf('%o', fileperms(dirname($other))), -4), 'save creates 0700 dir');

    file_put_contents($path . '.lock', '{"token":"other"}');
    CliTokenCacheStore::removeTokenCacheFile($path);
    assert_true(!file_exists($path) && !file_exists($path . '.lock'), 'remove deletes cache and lock');
    CliTokenCacheStore::removeTokenCacheFile($path);

    try {
        CliTokenCacheStore::saveTokenCacheFile($path, 'not json');
        fail('save invalid json', 'expected exception');
    } catch (\Volcengine\Common\ApiException $e) {
    }
};

/**
 * SSO delegate with stubbed OAuth / Portal HTTP calls.
 */
class StubSsoProvider extends SsoCredentialProvider
{
    public static $oauthCalls = 0;
    public static $portalTokens = [];
    public static $tokenPath;
    public static $diskTokenAtPortal = [];
    public static $returnRefreshToken = '';
    public static $invalidGrant = false;

    protected function doPost($url, $body)
    {
        self::$oauthCalls++;
        if (self::$invalidGrant) {
            throw new \Volcengine\Common\Auth\Providers\InvalidGrantApiException(
                'sso refresh_token rejected (invalid_grant): {"error":"invalid_grant"}'
            );
        }
        $response = ['access_token' => 'SSO_AT_' . self::$oauthCalls, 'expires_in' => 3600];
        if (self::$returnRefreshToken !== '') {
            $response['refresh_token'] = self::$returnRefreshToken;
        }
        return json_encode($response);
    }

    protected function doGet($url, $accessToken)
    {
        self::$portalTokens[] = $accessToken;
        $disk = json_decode(file_get_contents(self::$tokenPath), true);
        self::$diskTokenAtPortal[] = $disk['access_token'];
        return json_encode(['Result' => ['RoleCredentials' => [
            'AccessKeyId' => 'SSO_AK', 'SecretAccessKey' => 'SSO_SK', 'SessionToken' => 'SSO_ST',
            'Expiration' => time() + 3600,
        ]]]);
    }
}

$checks['sso explicit refresh writes back before portal and is reused'] = function ($root, OAuthMock $mock) {
    $cacheDir = $root . '/sso/cache';
    mkdir($cacheDir, 0700, true);
    $config = ['sso-session' => ['s' => ['start-url' => 'https://start.example.com', 'region' => 'cn-beijing']]];
    $profile = ['mode' => 'sso', 'sso-session-name' => 's', 'account-id' => '1', 'role-name' => 'r'];
    $tokenPath = CliTokenCacheStore::ssoTokenCachePath($cacheDir, 'https://start.example.com', 's');
    $content = json_encode([
        'start_url' => 'https://start.example.com',
        'session_name' => 's',
        'client_id' => 'cid',
        'client_secret' => 'csec',
        'client_secret_expires_at' => time() + 86400,
        'access_token' => 'SSO_AT_OLD',
        'refresh_token' => 'SSO_RT',
        // Within the 60-second expiry window: must be refreshed.
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 30),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $content = substr($content, 0, -2) . ",\n    \"x_big\": 98765432109876543210\n}";
    file_put_contents($tokenPath, $content);
    StubSsoProvider::$tokenPath = $tokenPath;
    StubSsoProvider::$oauthCalls = 0;
    StubSsoProvider::$portalTokens = [];
    StubSsoProvider::$diskTokenAtPortal = [];

    // Default: memory only.
    $creds = (new StubSsoProvider($profile, 'p', $config, $cacheDir))->getCredentials();
    assert_same('SSO_AK', $creds['AccessKeyId'], 'sso default credentials');
    assert_same($content, file_get_contents($tokenPath), 'sso default leaves cache unchanged');
    assert_same([basename($tokenPath)], dir_entries($cacheDir), 'sso default creates no lock/temp file');

    // Persistent: OAuth token written back before Portal call.
    $persistent = new StubSsoProvider($profile, 'p', $config, $cacheDir, true);
    $persistent->getCredentials();
    assert_true($persistent->isLastRefreshed() && $persistent->isLastPersisted(), 'sso persisted');
    assert_same('SSO_AT_2', StubSsoProvider::$diskTokenAtPortal[1], 'sso token written before portal call');
    $members = CliTokenCacheStore::parseObject(file_get_contents($tokenPath));
    assert_same('98765432109876543210', $members['x_big'][1], 'sso unknown big integer preserved');
    assert_same('"SSO_RT"', $members['refresh_token'][1], 'sso refresh_token kept');

    // New default provider reuses the OAuth token, still calls Portal.
    (new StubSsoProvider($profile, 'p', $config, $cacheDir))->getCredentials();
    assert_same(2, StubSsoProvider::$oauthCalls, 'sso oauth not called again');
    assert_same(['SSO_AT_1', 'SSO_AT_2', 'SSO_AT_2'], StubSsoProvider::$portalTokens, 'sso portal tokens');
    assert_same([basename($tokenPath)], dir_entries($cacheDir), 'sso no lock/temp file left');

    // Logout: the persistent provider must not renew from memory.
    CliTokenCacheStore::removeTokenCacheFile($tokenPath);
    set_private_property($persistent, 'expirationTime', 0);
    try {
        $persistent->getCredentials();
        fail('sso renewal after logout', 'expected exception');
    } catch (\Volcengine\Common\ApiException $e) {
        assert_true(strpos($e->getMessage(), "ve sso login") !== false, 'sso renewal after logout asks to run ve sso login');
    }
    assert_true(!file_exists($tokenPath), 'sso cache not resurrected');
};

$checks['sso invalid_grant asks to run ve sso login'] = function ($root, OAuthMock $mock) {
    $cacheDir = $root . '/sso/cache';
    mkdir($cacheDir, 0700, true);
    $config = ['sso-session' => ['s' => ['start-url' => 'https://start.example.com', 'region' => 'cn-beijing']]];
    $profile = ['mode' => 'sso', 'sso-session-name' => 's', 'account-id' => '1', 'role-name' => 'r'];
    $tokenPath = CliTokenCacheStore::ssoTokenCachePath($cacheDir, 'https://start.example.com', 's');
    $content = json_encode([
        'start_url' => 'https://start.example.com', 'session_name' => 's',
        'client_id' => 'cid', 'client_secret' => 'csec', 'client_secret_expires_at' => time() + 86400,
        'access_token' => 'SSO_AT_OLD', 'refresh_token' => 'SSO_RT',
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 10),
    ], JSON_UNESCAPED_SLASHES);
    file_put_contents($tokenPath, $content);
    StubSsoProvider::$tokenPath = $tokenPath;
    StubSsoProvider::$oauthCalls = 0;
    StubSsoProvider::$portalTokens = [];
    StubSsoProvider::$invalidGrant = true;
    try {
        foreach ([false, true] as $persistent) {
            try {
                (new StubSsoProvider($profile, 'p', $config, $cacheDir, $persistent))->getCredentials();
                fail('sso invalid_grant', 'expected exception');
            } catch (\Volcengine\Common\ApiException $e) {
                assert_same('Volcengine\\Common\\ApiException', get_class($e), 'sso invalid_grant exception class');
                assert_true(strpos($e->getMessage(), "'ve sso login'") !== false, 'sso invalid_grant hint');
            }
        }
    } finally {
        StubSsoProvider::$invalidGrant = false;
    }
    assert_same(2, StubSsoProvider::$oauthCalls, 'sso invalid_grant oauth calls');
    assert_same([], StubSsoProvider::$portalTokens, 'sso invalid_grant does not call portal');
    assert_same($content, file_get_contents($tokenPath), 'sso invalid_grant leaves cache unchanged');
    assert_same([basename($tokenPath)], dir_entries($cacheDir), 'sso invalid_grant creates no lock/temp file');
};

$checks['non-cache modes return credentials without refresh'] = function ($root, OAuthMock $mock) {
    $configPath = $root . '/config.json';
    file_put_contents($configPath, json_encode([
        'current' => 'p',
        'profiles' => ['p' => ['mode' => 'ak', 'access-key' => 'AK', 'secret-key' => 'SK']],
    ]));
    $result = CLIConfigCredentialProvider::refreshCliCredentials(null, $configPath);
    assert_same('AK', $result->getCredentials()['AccessKeyId'], 'ak credentials');
    assert_true(!$result->isRefreshed() && !$result->isPersisted() && $result->getPersistError() === null, 'ak not refreshed');
    assert_same(['config.json'], dir_entries($root), 'ak mode writes nothing');
};

check_json_helpers();
$mock = new OAuthMock();
try {
    foreach ($checks as $name => $fn) {
        run_check($name, $fn, $mock);
    }
} finally {
    $mock->stop();
}

echo "CLI token cache check passed." . PHP_EOL;
