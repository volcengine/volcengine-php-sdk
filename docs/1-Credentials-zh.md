[← 概览](0-Overview-zh.md) | 访问凭据[(English)](1-Credentials.md) | [Endpoint 配置 →](2-Endpoint-zh.md)

---

## 访问凭据

STS 使用独立的凭证交换重试规则：凭证被拒绝、凭证过期或请求过期本身不触发以相同交换参数再次尝试。瞬时网络、HTTP 状态码、限流规则和各 Provider 的次数语义保持不变。

Default／Lazy 的来源绑定也支持客户子类。每个请求单独保存链路选择状态，不克隆客户对象；取凭证和失效操作仍在原对象上调用其继承或覆盖的方法。嵌套链共享叶 Provider 缓存，操作结束后恢复共享链路状态，客户方法抛异常时也会恢复。

SDK 使用内部 `captureCredentialSource()` 入口，每次刷新后捕获新选中的嵌套来源。原内部 `bindCredentialSource()` 保留克隆及返回原类／子类的行为，兼容客户的 `self` 返回类型；SDK 请求不调用该旧入口或客户 `__clone`。

来源操作捕获更新后的来源并恢复共享链路状态后，再返回原值或传播异常，保证 PHP 5.5 下刷新失败也能安全处理。如果来源捕获本身失败，仍恢复共享状态，并优先抛出原捕获错误；两个操作都失败时保留原生异常链。

AssumeRole、OIDC、SAML 使用统一的响应诊断与校验：HTTP 非成功状态及 HTTP200 TOP／根级业务错误均保留真实状态、业务码、消息、RequestId 和独立正文快照。`Result.Credentials` 必须是对象，AK、SK、SessionToken 为非空字符串；已提供的 `CurrentTime`、`Expiration`、`ExpiredTime` 必须是有效 RFC3339 时间，全部校验通过后才能缓存。OIDC／SAML 未提供过期时间时仍使用原有本地 duration 估计。业务 Endpoint 不作为 STS Endpoint 兜底，代理与 TLS 配置优先级保持原有契约。

内置缓存 Provider 提供可选 `invalidateCredentials()`。Default／Lazy／CLI 向实际来源委托，业务请求冻结 Default 链的成功来源，避免交错异步请求失效另一来源；OIDC／SAML／ECS 清理内存凭证。SSO 跳过被拒绝的 profile STS 凭证并重读 OAuth 磁盘缓存，保留磁盘文件；console-login 连续失效仍拒绝同一磁盘 access token，保留 token 轮换恢复流程。自定义 Provider 无须新增方法。

火山引擎 PHP SDK 同时支持显式凭证配置，以及基于 `CredentialProvider` 的自动凭证解析。

### 凭证提供者概览

| Provider | 用途 | 是否自动刷新 | 典型场景 |
| --- | --- | --- | --- |
| 直接在 `Configuration` 中设置 `AK/SK` 或 `AK/SK/Token` | 显式传入固定或临时凭证 | 否 | 简单服务端接入 |
| `StaticCredentialProvider` | 通过 Provider 接口传入固定凭证 | 否 | 自定义凭证链或要求使用 provider 的客户端初始化 |
| `StsProvider` | STS AssumeRole | 否 | 基于角色的临时凭证（每次调用都请求 STS，需调用方自行缓存） |
| `OidcCredentialProvider` | STS AssumeRoleWithOIDC | 是 | OIDC 联邦身份 |
| `SamlCredentialProvider` | STS AssumeRoleWithSAML | 是 | SAML 联邦身份 |
| `EnvironmentVariableCredentialProvider` | 从环境变量读取 | 否 | CI/CD、容器注入 |
| `CLIConfigCredentialProvider` | 从 `~/.volcengine/config.json` 读取 | 视 mode 而定 | 复用 CLI 登录态或 profile |
| `EcsRoleCredentialProvider` | 从 ECS IMDS 读取 | 是 | ECS 实例角色凭证 |
| `CLIOrDefaultCredentialProvider` | 按 `ve` CLI 规则选择 profile，未选中时使用默认凭证链 | 取决于实际命中的 provider | 需要与 CLI profile 选择一致的工具 |
| `DefaultCredentialProvider` | 默认凭证链封装 | 取决于实际命中的 provider | 业务代码不显式写 AK/SK |

### AK、SK 设置

AK/SK 是由火山引擎用户在控制台创建的一对永久访问密钥。SDK 使用该密钥对每次请求进行签名，从而完成身份验证。

> ⚠️ **注意事项**
>
> 1. 不得在客户端嵌入或暴露 AK/SK。
> 2. 推荐使用配置中心或环境变量存储密钥。
> 3. 配置合理的最小权限访问策略。

**代码示例：**

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk("Your AK")
    ->setSk("Your SK")
    ->setRegion("cn-beijing")
    ->setVerifySsl(false)  #非必填，默认为true，是否验证ssl
    ->setDebug(true) #非必填，默认为false，是否开启debug模式
    ->setHost('open.volcengineapi.com') #非必填，默认为open.volcengineapi.com
    ->setSchema('https'); #非必填，默认为https，可选https或者http

$apiInstance = new \Volcengine\Vpc\Api\VPCApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);

$body = new \Volcengine\Vpc\Model\CreateVpcRequest();
$body->setClientToken("token-123456789")
    ->setCidrBlock("192.168.0.0/16")
    ->setDnsServers(array("10.0.0.1", "10.1.1.2"));

try {
    $result = $apiInstance->createVpc($body);
    $responseMetaData = $result->offsetGet('ResponseMetadata');  //包含了返回的请求信息，action + version + RequestId + service + Region
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

### STS Token 设置

STS（Security Token Service）是火山引擎提供的临时访问凭证机制。开发者通过服务端调用 STS 接口获取临时凭证（临时 AK、SK 和 Token），有效期可配置，适用于安全要求较高的场景。

> ⚠️ **注意事项**
>
> 1. 最小权限：仅授予调用方访问所需资源的最小权限，避免使用 * 通配符授予全资源、全操作权限。
> 2. 设置合理的有效期: 请根据实际情况设置合理有效期，越短越安全，建议不要超过1小时。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk('Your AK')
    ->setSk('Your SK')
    ->setSessionToken('Your session token')
    ->setRegion("cn-beijing");

$apiInstance = new \Volcengine\Vpc\Api\VPCApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new \GuzzleHttp\Client(),
    $config
);

$body = new \Volcengine\Vpc\Model\CreateVpcRequest();
$body->setClientToken("token-123456789")
    ->setCidrBlock("192.168.0.0/16")
    ->setDnsServers(array("10.0.0.1", "10.1.1.2"));

try {
    $result = $apiInstance->createVpc($body);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

### Static Credential Provider

直接使用 `setAk()` / `setSk()` 仍是最简单的方式。只有当代码需要传入 `CredentialProvider` 时，再使用 `StaticCredentialProvider`。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Volcengine\Common\Auth\Providers\StaticCredentialProvider(
            "Your AK",
            "Your SK",
            "Your session token" // 可选
        )
    );
```

### AssumeRole

动态访问凭证信息。`StsProvider::getCredentials()` 每次调用都会请求 STS `AssumeRole`，校验后返回 `Result.Credentials`，自身不维护本地缓存或过期前刷新窗口。AK、SK、SessionToken 必须为非空字符串，已提供的时间字段必须有效；畸形 `ResponseMetadata.Error` 也会拒绝。默认重试瞬时网络错误及 HTTP `429/500/502/503/504`，取消与 TLS 错误终止；`501/505/599` 不仅凭状态重试，但可按业务码判断。`setMaxRetries()` 指首次请求之后的额外重试次数，`0` 表示不重试。OIDC／SAML 表单 STS 保留 HTTP 429 和全部 5xx 的原有重试范围。

> ⚠️ **注意事项**
>
> 1. 最小权限：仅授予调用方访问所需资源的最小权限，避免使用 * 通配符授予全资源、全操作权限。
> 2. 设置合理的有效期: 请根据实际情况设置合理有效期，越短越安全，最长不能超过12小时。
> 3. 细粒度角色: 角色应绑定精细的访问控制策略，仅允许访问特定服务、资源、操作，防止角色滥用。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$sts = new \Volcengine\Common\Auth\Providers\StsProvider(
    "Your ak", # 必填，子账号的ak
    "Your sk", # 必填，子账号的sk
    "Your role name",  # 必填，子账号的角色TRN，如trn:iam::2110400000:role/role123  ,此处填写role123
    "Your account id",  # 必填，子账号的角色TRN，如trn:iam::2110400000:role/role123  ,此处填写2110400000
    "cn-beijing", # 非必填，请求服务器区域地址，默认cn-north-1
    "3600", # 非必填，有效期默认3600秒
    "https", # 非必填，域名前缀，默认https
    "sts.volcengineapi.com", # 非必填，请求域名，默认sts.volcengineapi.com
    '{"Statement":[{"Effect":"Allow","Action":["vpc:CreateVpc"],"Resource":["*"],"Condition":{"StringEquals":{"volc:RequestedRegion":["cn-beijing"]}}}]}' # 非必填，授权策略，默认为空
);

// 可选：调整重试配置。maxRetries 表示额外重试次数。
// $sts->setMaxRetries(3)
//     ->setRetryInterval(1);

// 可选：通过正向代理访问 STS，并自定义 TLS 信任。
// $sts->setProxyUrl('http://user:pass@10.0.0.1:8080') // 正向代理，格式 scheme://[user:password@]host:port；Basic 认证；留空依次回退到 Configuration 和代理环境变量
//     ->setCaFile('/path/to/ca.pem')                  // 自定义 CA 证书（PEM），用于校验 STS 服务端证书；留空使用系统根证书信任库
//     ->setInsecureSkipVerify(false);                 // 传 true 才会跳过 STS TLS 证书校验（仅限联调，生产禁用）

try {
    $result = $sts->getCredentials();
    print_r($result);
    /**
    * $result返回结果如下
    * Array
    * (
    * [ExpiredTime] => 2025-10-27T12:08:12+08:00   # 临时凭证的过期时间
    * [CurrentTime] => 2025-10-27T11:08:12+08:00   # 临时凭证的生成时间
    * [AccessKeyId] => ************  # 临时凭证的ak
    * [SecretAccessKey] => ************  #临时凭证的sk
    * [SessionToken] => ***************  #临时凭证的token
    * )
    */
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

```

### OIDC 凭证提供者

`OidcCredentialProvider` 通过 STS AssumeRoleWithOIDC 获取临时凭证并缓存复用，在到期前自动刷新。过期时间优先使用 STS 返回的 `Expiration`；若响应中未携带该字段，则按本地 `durationSeconds` 估算。建议把 `durationSeconds` 设得略短，留出网络与时钟漂移余量。

支持的 OIDC 环境变量：

- `VOLCENGINE_OIDC_ROLE_TRN`
- `VOLCENGINE_OIDC_TOKEN_FILE`
- `VOLCENGINE_OIDC_ROLE_SESSION_NAME`
- `VOLCENGINE_OIDC_ROLE_POLICY`
- `VOLCENGINE_OIDC_STS_ENDPOINT`

可以直接传参构造，也可以通过 `OidcCredentialProvider::fromEnvironment()` 从环境变量创建。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Volcengine\Common\Auth\Providers\OidcCredentialProvider(
    "trn:iam::1234567890:role/oidc-role",   // roleTrn（必填）
    "/var/run/secrets/oidc/token",           // oidcTokenFile（必填）
    "credentials-php-demo",                  // roleSessionName（可选）
    null,                                    // rolePolicy（可选）
    "sts.volcengineapi.com"                  // stsEndpoint（可选）
);

// 可选：通过 fluent setter 调整重试参数
// $provider->setSchema('https')       // 'http' 或 'https'，默认 'https'
//          ->setMaxRetries(3)          // 额外重试次数；0 = 不重试，默认 3
//          ->setRetryInterval(1);      // 重试间隔秒数，默认 1

// 可选：通过正向代理访问 STS，并自定义 TLS 信任。
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // 正向代理；留空依次回退到 Configuration 和代理环境变量
//          ->setCaFile('/path/to/ca.pem')                  // 自定义 CA 证书（PEM）；留空使用系统根证书信任库
//          ->setInsecureSkipVerify(false);                 // 传 true 才会跳过 STS TLS 证书校验（仅限联调）

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

基于环境变量的示例：

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

putenv("VOLCENGINE_OIDC_ROLE_TRN=trn:iam::1234567890:role/oidc-role");
putenv("VOLCENGINE_OIDC_TOKEN_FILE=/var/run/secrets/oidc/token");

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        \Volcengine\Common\Auth\Providers\OidcCredentialProvider::fromEnvironment()
    );
```

### SAML 凭证提供者

`SamlCredentialProvider` 通过 SAML 2.0 IdP 返回的 SAML 断言调用 STS `AssumeRoleWithSAML` 接口换取临时凭证并缓存复用，在到期前自动刷新。过期时间优先使用 STS 返回的 `Expiration`；若响应中未携带该字段，则按本地 `durationSeconds` 估算。建议把 `durationSeconds` 设得略短，留出网络与时钟漂移余量。

> ⚠️ **注意事项**
>
> 1. 最小权限原则。
> 2. 合理的有效期；建议不超过 1 小时。
> 3. `samlAssertion` 为 IdP 返回的 base64 编码的 SAML Response。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Volcengine\Common\Auth\Providers\SamlCredentialProvider(
    "YourRoleName",                            // roleName（必填）
    "1234567890",                              // account id（必填）
    "MyIdp",                                   // SAML provider 名称（必填）
    "BASE64_ENCODED_SAML_RESPONSE_FROM_IDP",   // SAML assertion（必填）
    null,                                      // role policy（可选）
    "sts.volcengineapi.com"                    // sts endpoint（可选）
);

// 可选：通过 fluent setter 调整重试参数
// $provider->setSchema('https')       // 'http' 或 'https'，默认 'https'
//          ->setMaxRetries(3)          // 额外重试次数；0 = 不重试，默认 3
//          ->setRetryInterval(1);      // 重试间隔秒数，默认 1

// 可选：通过正向代理访问 STS，并自定义 TLS 信任。
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // 正向代理；留空依次回退到 Configuration 和代理环境变量
//          ->setCaFile('/path/to/ca.pem')                  // 自定义 CA 证书（PEM）；留空使用系统根证书信任库
//          ->setInsecureSkipVerify(false);                 // 传 true 才会跳过 STS TLS 证书校验（仅限联调）

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### STS 代理与 TLS 配置（AssumeRole / OIDC / SAML）

`StsProvider`、`OidcCredentialProvider` 与 `SamlCredentialProvider` 共享三个可选的
fluent setter，用于控制 SDK 访问 STS 端点的方式。适用于客户端位于企业内网需经统一
出口代理访问公网，或代理对 HTTPS 流量做 TLS 拦截（使用私有 CA 重新签发证书）的场景。

当上述 Provider 直接设置到 `Configuration` 时，已有的 `setProxy()`、
`setHttpProxy()` 和 `setHttpsProxy()` 也会用于 STS 凭证请求。优先级为：
Provider 的 `setProxyUrl()` > `Configuration::setProxy()` > HTTP/HTTPS 分项代理 >
标准代理环境变量。该回退只传播代理；Provider 的 TLS 设置与业务 API 的 TLS 设置保持独立。

代理空值语义与业务 API 请求一致。Provider 的 `setProxyUrl()` 留空时不覆盖
Configuration。Configuration 的有效代理为 `null` 时不设置 Guzzle `proxy` 选项，
可继续使用环境变量；`''` 表示显式关闭代理。代理映射会原样传递：空映射或未包含当前
请求协议的映射可回退到对应环境变量。协议值为空字符串 `''`（如 `['https' => '']`）
时关闭该协议的代理；协议值为 `null`（如 `['https' => null]`）按未设置处理，
可回退到该协议的环境代理。

| 方法 | 用途 | 默认值 |
| --- | --- | --- |
| `setProxyUrl($url)` | 正向代理，格式 `scheme://[user:password@]host:port`。代理认证信息以 Basic 方式随请求发送；用户名或密码中的特殊字符需按 RFC 3986 百分号编码。留空时依次回退到 `Configuration` 代理和标准 `HTTP_PROXY` / `HTTPS_PROXY` / `NO_PROXY` 环境变量（由 Guzzle/curl 处理）。 | 未设置（回退 Configuration/环境变量） |
| `setCaFile($path)` | 自定义 CA 证书文件路径（PEM），用于校验 STS 服务端证书。当 STS/代理证书由未安装到系统信任库的私有 CA 签发时使用。 | 未设置（系统根证书） |
| `setInsecureSkipVerify($bool)` | 置为 `true` 时跳过 STS TLS 证书链与主机名校验。 | `false` |

> ⚠️ **注意事项**
>
> 1. `setInsecureSkipVerify(true)` 会关闭证书校验，使连接易受中间人攻击，仅限联调；
>    生产环境请改用 `setCaFile()` 显式信任所需的 CA 证书。
> 2. `setInsecureSkipVerify(true)` 优先级高于 `setCaFile()`；两者同时设置时，
>    CA 文件仍必须存在且可读。
> 3. 非法的 Provider 代理地址或不可读的 CA 文件会在获取凭证时抛出
>    `InvalidArgumentException`。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

// 示例：经使用私有 CA 做 HTTPS 拦截的企业代理执行 AssumeRole。
// OidcCredentialProvider / SamlCredentialProvider 用法相同。
$sts = new \Volcengine\Common\Auth\Providers\StsProvider(
    "Your ak",
    "Your sk",
    "Your role name",
    "Your account id",
    "cn-beijing"
);
$sts->setProxyUrl('http://user:pass@10.0.0.1:8080')
    ->setCaFile('/etc/pki/corp-ca.pem');
    // ->setInsecureSkipVerify(true); // 仅限联调

$result = $sts->getCredentials();
print_r($result);
```

### 环境变量凭证提供者

`EnvironmentVariableCredentialProvider` 支持从以下环境变量读取凭证：

- `VOLCENGINE_ACCESS_KEY`
- `VOLCENGINE_SECRET_KEY`
- `VOLCENGINE_SESSION_TOKEN`，可选

实现中同时兼容以下历史环境变量：

- `VOLCSTACK_ACCESS_KEY_ID` / `VOLCSTACK_ACCESS_KEY`
- `VOLCSTACK_SECRET_ACCESS_KEY` / `VOLCSTACK_SECRET_KEY`
- `VOLCSTACK_SESSION_TOKEN`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

putenv("VOLCENGINE_ACCESS_KEY=YourAK");
putenv("VOLCENGINE_SECRET_KEY=YourSK");

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Volcengine\Common\Auth\Providers\EnvironmentVariableCredentialProvider()
    );
```

### CLI 配置凭证提供者

`CLIConfigCredentialProvider` 默认读取 `~/.volcengine/config.json`。

- 配置文件路径优先级：构造函数 `configPath` > `VOLCENGINE_CLI_CONFIG_FILE` > `~/.volcengine/config.json`
- Profile 优先级：构造函数 `profileName` > `VOLCENGINE_PROFILE` / `VOLCSTACK_PROFILE` > 配置文件中的 `current` > `default`

支持的 profile mode：

- `ak` 或空（同时支持 `session-token` 字段以承载静态 STS 凭证）
- `ramrolearn`，内部委托给 `StsProvider`；支持 `access-key`、`secret-key`、`role-name`、`account-id`，可选 `region`
- `oidc`，内部委托给 `OidcCredentialProvider`
- `ecsrole`，内部委托给 `EcsRoleCredentialProvider`
- `sso`，从 CLI sso 缓存读取 STS 凭证；access token 过期时 SDK 默认通过 OAuth 在内存中续期（`refreshCliCredentials()` 可刷新并写回缓存），内部委托给 `SsoCredentialProvider`
- `console-login`，从 CLI console-login 缓存读取 STS 凭证；access token 过期时 SDK 默认通过 OAuth `refresh_token` 在内存中续期（`refreshCliCredentials()` 可刷新并写回缓存），内部委托给 `ConsoleLoginCredentialProvider`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Volcengine\Common\Auth\Providers\CLIConfigCredentialProvider(
            "prod",
            getenv("HOME") . "/.volcengine/config.json"
        )
    );
```

#### 运行时刷新行为（sso / console-login）

`sso` 与 `console-login` 模式下，SDK 提供两种刷新方式：

- **默认（`new CLIConfigCredentialProvider()` / 默认凭证链）：只在内存中刷新**。每次需要续期时，SDK 都会重新读取 `~/.volcengine/login/cache/*.json`（console-login）或 `~/.volcengine/sso/cache/*.json`（SSO）；缓存中的 `access_token` 尚未进入到期窗口（60 秒）时直接使用，否则用缓存中的 `refresh_token` 调 OAuth `/token` 续期，结果只保存在内存中，不写任何文件、不创建锁文件。SSO 模式续期后再调 Portal `GetRoleCredentials` 获取 STS 三元组。
- **主动刷新（`CLIConfigCredentialProvider::refreshCliCredentials()`）：刷新并写回缓存**。适用于接入 CLI 凭证的命令行工具：在每次命令开始时调用，`access_token` 过期时续期并写回缓存，后续进程（包括默认方式）直接复用，不必每次都刷新。返回的 `CliRefreshResult` 提供 `getCredentials()`、`isRefreshed()`、`isPersisted()`、`getPersistError()`。其他 mode 直接返回凭证，`isRefreshed()` 为 `false`。
- **持久化 Provider（`CLIConfigCredentialProvider::createPersistent()`）**：需要长期复用同一凭证对象时使用，首次获取与后续到期续期都会写回缓存；最近一次写回失败的原因可通过 `getLastPersistError()` 获取。

主动刷新遵循 ve 与各语言 SDK 共用的共享缓存协议（实现见 [`CliTokenCacheStore.php`](../src/Common/Auth/Providers/CliTokenCacheStore.php)）：

- 刷新 OAuth token 不加锁；写回时持有 `<缓存文件>.lock`（以 `fopen` 的 `x` 模式原子创建）。锁已存在时跳过写回，不等待、不报错；锁文件超过 10 秒（按修改时间）视为残留，删除后再试一次。持锁后重读缓存。
- 缓存已被删除（`ve logout` / `ve sso logout`）则不重建；缓存已被其他进程更新则放弃写回。这两种情况下 `isPersisted()` 为 `false`，`getPersistError()` 为 `null`。
- 写回以磁盘上的最新内容为基底，只覆盖本次更新的顶层字段（console-login：`access_token`、`issued_at`、`expires_in`，以及服务端返回非空值时的 `refresh_token`、`token_type`、`id_token`、`scope`；SSO：`access_token`、`expires_at`，以及非空时的 `refresh_token`），其他字段（包括未知字段和大整数）按原始 JSON 文本保留。
- 写回通过同目录临时文件（权限 `0600`）+ `rename` 原子替换，不会先删除目标文件；PHP 8.1+ 会在替换前调用 `fsync`。
- rename 前会再次确认锁仍属于本进程、缓存与持锁重读的内容一致，否则跳过写回（凭证照常返回）。这只能缩小、不能完全消除与 login/logout 并发时的窗口：极端时序下，logout 后缓存可能被写回一次，或一次新的 login 被覆盖；重新执行 `ve logout` / `ve login` 即可。
- 目录不可写、磁盘已满等写回失败时，`getPersistError()` 给出原因；返回的凭证仍然可用，缓存文件保持原样，下一个进程会重新刷新。写回失败从不抛出异常。
- SSO 模式先写回 OAuth token，再调 Portal `GetRoleCredentials`；角色 STS 只保存在内存中，SDK 不写 `config.json`。
- `CliTokenCacheStore::saveTokenCacheFile()` / `removeTokenCacheFile()` 供登录、登出场景使用：先删除锁文件，再写入或删除缓存，不等待锁。

两种方式的共同行为：

- **登出**：缓存被删除后，SDK 不会再用内存中的 `refresh_token` 续期；已经取得的 STS 在到期前仍可使用。
- **refresh_token 失效**：服务端拒绝 `refresh_token`（HTTP 400 `invalid_grant`）时，SDK 报错并提示重跑 `ve login`（console-login）或 `ve sso login`（SSO）。由于每次续期都从磁盘读取最新缓存，不再额外重读磁盘重试。

```php
<?php
use Volcengine\Common\Auth\Providers\CLIConfigCredentialProvider;

// 默认配置文件；profile 优先级：VOLCENGINE_PROFILE > VOLCSTACK_PROFILE > 配置中的 `current` > `default`
$result = CLIConfigCredentialProvider::refreshCliCredentials();
if ($result->getPersistError() !== null) {
    // 凭证可用，只是未能写回缓存
}
$credentials = $result->getCredentials();
echo $credentials['AccessKeyId'];
```

### CLI 或默认凭证提供者

`CLIOrDefaultCredentialProvider` 按 `ve` CLI 执行命令时的规则选择凭证：选中 CLI profile 时使用该 profile，否则使用 SDK 默认凭证链。选择在构造函数中一次完成。

1. 读取 CLI 配置文件：构造参数 `configPath` > `VOLCENGINE_CLI_CONFIG_FILE` > `~/.volcengine/config.json`（与 `CLIConfigCredentialProvider` 相同）。文件不存在、不可读或格式错误（JSON 非法，或顶层、`current`、`profiles`、profile 条目的 JSON 类型不符）时视为没有配置，与 CLI 一致。
2. 显式传入的 `profileName`（去除首尾空白后非空）必须存在于配置中，否则抛出 `ApiException`：`profile '<name>' not found in config file.`。来源为 `explicit`。
3. 未显式指定时，profile 名依次取配置中的 `current`、`VOLCENGINE_PROFILE`、`VOLCSTACK_PROFILE`（`current` 优先于环境变量）。该 profile 存在则使用（来源为 `current`、`env:VOLCENGINE_PROFILE` 或 `env:VOLCSTACK_PROFILE`）；不存在则使用默认凭证链。
4. 选中的 profile 交给 `CLIConfigCredentialProvider` 解析，并显式传入 profile 名，因此 `VOLCENGINE_ACCESS_KEY` / `VOLCENGINE_SECRET_KEY` 等凭证环境变量不会覆盖该 profile。
5. 未选中 profile 时，若 `VOLCENGINE_DISABLE_DEFAULT_CREDENTIALS=true`（精确匹配）则抛出 `ApiException`；否则使用 `DefaultCredentialProvider`（来源为 `default-chain`）。

`getProfileName()` 返回选中的 profile（使用默认凭证链时为 `null`），`getSource()` 返回选择来源，`usesDefaultChain()` 表示是否使用默认凭证链。`sso` / `console-login` 的 token 只在内存中刷新，不写任何文件；需要刷新并写回 token 缓存时使用 `CLIConfigCredentialProvider::refreshCliCredentials()`。

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

use Volcengine\Common\Auth\Providers\CLIOrDefaultCredentialProvider;

$provider = new CLIOrDefaultCredentialProvider(); // 或 new CLIOrDefaultCredentialProvider("prod")
// 例如输出 "current 'dev'" 或 "default-chain NULL"
echo $provider->getSource(), ' ', var_export($provider->getProfileName(), true), PHP_EOL;

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### ECS 角色凭证提供者

`EcsRoleCredentialProvider` 从 ECS IMDS 中读取临时凭证。

- `roleName` 优先级：构造参数 > `VOLCENGINE_ECS_METADATA` > 从 IMDS 自动探测
- 禁用开关：`VOLCENGINE_ECS_METADATA_DISABLED=true`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

// 省略参数时，将读取 VOLCENGINE_ECS_METADATA 或从 IMDS 自动探测角色名。
$provider = \Volcengine\Common\Auth\Providers\EcsRoleCredentialProvider::create("your-ecs-role-name");

// 可选：通过 fluent setter 调整重试和超时参数
// $provider->setMaxRetries(3)            // 额外重试次数；0 = 不重试，默认 3
//          ->setRetryInterval(1)          // 重试间隔秒数，默认 1
//          ->setConnectTimeout(1)         // 连接超时秒数，默认 1
//          ->setReadTimeout(1)            // 读取超时秒数，默认 1
//          ->setExpireBufferSeconds(300); // 过期前提前刷新的缓冲秒数，默认 300

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### 默认凭证提供者

当 `ak`、`sk` 和 `credentialProvider` 都未设置时，SDK 会自动使用 `DefaultCredentialProvider`。通常不需要业务方手动拼默认凭证链，除非要自定义链路选项。

默认凭证链顺序：

1. `EnvironmentVariableCredentialProvider`
2. `OidcCredentialProvider`
3. `CLIConfigCredentialProvider`
4. `EcsRoleCredentialProvider`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Volcengine\Common\Auth\Providers\DefaultCredentialProvider()
    );
```

---

[← 概览](0-Overview-zh.md) | 访问凭据[(English)](1-Credentials.md) | [Endpoint 配置 →](2-Endpoint-zh.md)
