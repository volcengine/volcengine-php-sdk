<?php

// CLI 配置 profile 的 AssumeRole 模式：规范名 iamrole，兼容旧名 ramrolearn。
// 只使用占位凭证；不调用 StsProvider::getCredentials()，不发真实网络请求。

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($vendorAutoload)) {
    require_once $vendorAutoload;
}
require_once __DIR__ . '/../src/Common/autoload.php';

use Volcengine\Common\ApiException;
use Volcengine\Common\Auth\Providers\CLIConfigCredentialProvider;
use Volcengine\Common\Auth\Providers\Provider;
use Volcengine\Common\Auth\Providers\StsProvider;

class IamRoleFakeDelegate extends Provider
{
    public $calls = 0;

    public function getCredentials()
    {
        $this->calls++;
        return [
            'AccessKeyId' => 'placeholder-sts-ak',
            'SecretAccessKey' => 'placeholder-sts-sk',
            'SessionToken' => 'placeholder-sts-token',
        ];
    }
}

function assert_same($expected, $actual, $label)
{
    if ($expected !== $actual) {
        fwrite(STDERR, $label . " failed: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
}

function assert_true($condition, $label)
{
    assert_same(true, (bool) $condition, $label);
}

function get_private_property($object, $property)
{
    $ref = new \ReflectionProperty(get_class($object), $property);
    $ref->setAccessible(true);
    return $ref->getValue($object);
}

function set_private_property($object, $property, $value)
{
    $ref = new \ReflectionProperty(get_class($object), $property);
    $ref->setAccessible(true);
    $ref->setValue($object, $value);
}

function write_profile($configPath, array $profile)
{
    $config = [
        'current' => 'other',
        'profiles' => ['test' => $profile],
    ];
    if (file_put_contents($configPath, json_encode($config)) === false) {
        throw new \RuntimeException('failed to write config: ' . $configPath);
    }
}

function assume_role_profile($mode, $region = 'cn-shanghai', $drop = null)
{
    $profile = [
        'mode' => $mode,
        'access-key' => 'placeholder-ak',
        'secret-key' => 'placeholder-sk',
        'role-name' => 'placeholder-role',
        'account-id' => '2100000000',
    ];
    if ($region !== null) {
        $profile['region'] = $region;
    }
    if ($drop !== null) {
        unset($profile[$drop]);
    }
    return $profile;
}

// 只解析配置并创建委托，不触发委托的 getCredentials()。
function load_delegate($configPath)
{
    $provider = new CLIConfigCredentialProvider('test', $configPath);
    $method = new \ReflectionMethod($provider, 'loadFromConfig');
    $method->setAccessible(true);
    $loaded = $method->invoke($provider);
    return [$provider, $loaded];
}

function load_error($configPath)
{
    $provider = new CLIConfigCredentialProvider('test', $configPath);
    try {
        $provider->getCredentials();
    } catch (ApiException $e) {
        assert_same(null, get_private_property($provider, 'delegate'), 'no delegate after error');
        return $e->getMessage();
    }
    fwrite(STDERR, 'expected ApiException for ' . $configPath . PHP_EOL);
    exit(1);
}

function check_assume_role_mode($configPath, $mode)
{
    $label = 'mode ' . var_export($mode, true);
    write_profile($configPath, assume_role_profile($mode));
    list($provider, $loaded) = load_delegate($configPath);

    assert_same(null, $loaded, $label . ' returns no static credentials');
    $delegate = get_private_property($provider, 'delegate');
    assert_true($delegate instanceof StsProvider, $label . ' delegates to StsProvider');
    assert_same('placeholder-ak', get_private_property($delegate, 'ak'), $label . ' access key');
    assert_same('placeholder-sk', get_private_property($delegate, 'sk'), $label . ' secret key');
    assert_same('placeholder-role', get_private_property($delegate, 'roleName'), $label . ' role name');
    assert_same('2100000000', get_private_property($delegate, 'accountId'), $label . ' account id');
    assert_same('cn-shanghai', get_private_property($delegate, 'region'), $label . ' region');

    // 用占位委托替换 StsProvider，确认 getCredentials() 走委托而不是静态 AK。
    $fake = new IamRoleFakeDelegate();
    set_private_property($provider, 'delegate', $fake);
    $credentials = $provider->getCredentials();
    assert_same('placeholder-sts-ak', $credentials['AccessKeyId'], $label . ' delegated access key');
    assert_same('placeholder-sts-token', $credentials['SessionToken'], $label . ' delegated session token');
    assert_same(1, $fake->calls, $label . ' delegate call count');
}

$assumeRoleModes = ['iamrole', 'ramrolearn'];
// 现有实现先 trim() 再 strtolower()，两种写法都走同一套归一化。
$variantModes = ['IamRole', 'IAMROLE', ' IAMROLE ', " iamrole\t", 'RamRoleArn', 'RAMROLEARN', " ramrolearn\n"];
// iamroletrn 从未发布，不作为别名接受。
$unknownModes = ['iamroletrn', 'IamRoleTrn', 'iam-role', 'iam_role', 'iamrolex', 'ramrole', 'rolearn', 'assumerole'];
$requiredFields = ['access-key', 'secret-key', 'role-name', 'account-id'];
$expectedDefaultRegion = 'cn-beijing';
$expectedMissingFieldError = CLIConfigCredentialProvider::PROVIDER_NAME
    . ": access-key, secret-key, role-name, and account-id are all required for iamrole mode in profile 'test'";

$configPath = tempnam(sys_get_temp_dir(), 'cli_config_iamrole_');
register_shutdown_function(function () use ($configPath) {
    @unlink($configPath);
});

foreach (array_merge($assumeRoleModes, $variantModes) as $mode) {
    check_assume_role_mode($configPath, $mode);
}

foreach ($assumeRoleModes as $mode) {
    write_profile($configPath, assume_role_profile($mode, null));
    list($provider, $loaded) = load_delegate($configPath);
    $delegate = get_private_property($provider, 'delegate');
    assert_same($expectedDefaultRegion, get_private_property($delegate, 'region'), "mode '{$mode}' default region");
}

foreach ($requiredFields as $field) {
    foreach (array_merge($assumeRoleModes, $variantModes) as $mode) {
        write_profile($configPath, assume_role_profile($mode, 'cn-shanghai', $field));
        // 各种写法报完全相同、只提到 iamrole 的错误。
        assert_same(
            $expectedMissingFieldError,
            load_error($configPath),
            'mode ' . var_export($mode, true) . " missing {$field}"
        );
    }
}

foreach ($assumeRoleModes as $mode) {
    $profile = assume_role_profile($mode);
    $profile['role-name'] = '   ';
    write_profile($configPath, $profile);
    assert_same($expectedMissingFieldError, load_error($configPath), "mode '{$mode}' blank role-name");
}

foreach ($unknownModes as $mode) {
    write_profile($configPath, assume_role_profile($mode));
    assert_same(
        CLIConfigCredentialProvider::PROVIDER_NAME . ': unsupported mode: ' . strtolower(trim($mode)),
        load_error($configPath),
        "unknown mode '{$mode}'"
    );
}

echo "CLI config iamrole mode check passed." . PHP_EOL;
