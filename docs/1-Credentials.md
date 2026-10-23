[← Overview](0-Overview.md) | Credentials[(中文)](1-Credentials-zh.md) | [Endpoint →](2-Endpoint.md)

---

## Credentials

STS uses separate retry rules for credential exchange. Rejected or expired credentials and expired requests alone do not trigger another attempt with unchanged exchange input. Transient network, HTTP status and throttling rules, and each provider's attempt budget, remain unchanged.

Default/Lazy source binding also covers customer subclasses. Each request saves chain routing state separately, without cloning the customer object; retrieval and invalidation still call its inherited or overridden methods on that object. Nested chains share leaf caches, and routing state is restored after the operation even when a customer method throws.

The SDK uses the internal `captureCredentialSource()` entry point and captures any newly selected nested source after each refresh. The existing internal `bindCredentialSource()` method retains its clone and original-class/subclass return behavior, including customer `self` return types; SDK requests do not invoke it or customer `__clone` hooks.

Source operations capture the updated source and restore shared routing state before returning the original value or propagating an exception. This also keeps refresh failures safe on PHP 5.5. If source capture itself fails, shared state is still restored and that original capture error takes precedence, preserving the native exception chain when both operations fail.

AssumeRole, OIDC and SAML share response diagnostics and validation. HTTP errors and HTTP200 TOP/root business errors retain the real status, business code, message, RequestId and an independent body snapshot. `Result.Credentials` must be an object with nonempty string AK, SK and SessionToken. Supplied `CurrentTime`, `Expiration` and `ExpiredTime` must be valid RFC3339 timestamps; validation completes before cache updates. OIDC/SAML retain their local duration estimate when no expiry is supplied. Business Endpoint is not a fallback for STS Endpoint, and existing proxy/TLS precedence is preserved.

Built-in cached providers expose optional `invalidateCredentials()`. Default/Lazy/CLI delegate to the actual source; business requests freeze the successful Default chain source so interleaved asynchronous requests invalidate the correct provider. OIDC/SAML/ECS clear memory credentials. SSO skips rejected profile STS credentials and reloads the OAuth disk snapshot without deleting the file. Console-login retains its rejected-token marker across repeated invalidation and preserves disk token rotation recovery. Custom providers need no additional methods.

The Volcengine PHP SDK supports explicit credentials and `CredentialProvider`-based automatic resolution.

### Credential Providers Overview

| Provider | Purpose | Refresh Support | Typical Scenario |
| --- | --- | --- | --- |
| Direct `Configuration` (`AK/SK` or `AK/SK/Token`) | Explicit static or temporary credentials | No | Simple server-side integration |
| `StaticCredentialProvider` | Static credentials through the provider interface | No | Custom provider chains or provider-based client setup |
| `StsProvider` | STS AssumeRole | No | Role-based temporary credentials |
| `OidcCredentialProvider` | STS AssumeRoleWithOIDC | Yes | OIDC federation |
| `SamlCredentialProvider` | STS AssumeRoleWithSAML | Yes | SAML federation |
| `EnvironmentVariableCredentialProvider` | Read from env vars | No | CI/CD and container env injection |
| `CLIConfigCredentialProvider` | Read from `~/.volcengine/config.json` | Depends on mode | Reuse CLI login/profile |
| `EcsRoleCredentialProvider` | Read from ECS IMDS | Yes | ECS instance role credentials |
| `CLIOrDefaultCredentialProvider` | CLI profile selected like the `ve` CLI, else the default chain | Depends on delegated provider | Tools that follow the CLI profile selection |
| `DefaultCredentialProvider` | Chain wrapper | Depends on delegated provider | No AK/SK in application code |

### AK/SK

AK/SK is a pair of permanent access keys created in the Volcengine console. The SDK signs each request to authenticate.

> ⚠️ **Notes**
>
> 1. Do not embed or expose AK/SK in client-side applications.
> 2. Use a configuration center or environment variables.
> 3. Follow least privilege principles.

**Example:**

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk("Your AK")
    ->setSk("Your SK")
    ->setRegion("cn-beijing")
    ->setVerifySsl(false)  # optional, default true
    ->setDebug(true)       # optional, default false
    ->setHost('open.volcengineapi.com') # optional, default open.volcengineapi.com
    ->setSchema('https');  # optional, default https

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
    $responseMetaData = $result->offsetGet('ResponseMetadata');
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling VPCApi->createVpc: ', $e->getMessage(), PHP_EOL;
}

?>
```

### STS Token

STS (Security Token Service) provides temporary credentials (temporary AK/SK and Token).

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Use a reasonable TTL. Shorter is safer; avoid exceeding 1 hour.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setAk('Your AK')
    ->setSk('Your SK')
    ->setSessionToken('Your session token')
    ->setRegion("cn-beijing");

$apiInstance = new \Volcengine\Vpc\Api\VPCApi(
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

Direct `setAk()` / `setSk()` remains the simplest path. Use `StaticCredentialProvider` when your code expects a `CredentialProvider`.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider(
        new \Volcengine\Common\Auth\Providers\StaticCredentialProvider(
            "Your AK",
            "Your SK",
            "Your session token" // optional
        )
    );
```

### AssumeRole

AssumeRole provides dynamic credentials. `StsProvider::getCredentials()` calls STS `AssumeRole` on every invocation and validates `Result.Credentials` before returning it; it has no local cache or refresh window. AK, SK and SessionToken must be nonempty strings, supplied timestamps must be valid, and malformed `ResponseMetadata.Error` is rejected. Transient network failures and HTTP `429/500/502/503/504` are retried; cancellation and TLS failures stop. `501/505/599` do not trigger retries solely by status, but business codes can qualify. `setMaxRetries()` specifies extra attempts after the first request; `0` disables retries. OIDC/SAML form STS retains its original HTTP 429 and all 5xx retry range.

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Choose a reasonable TTL; maximum is 12 hours.
> 3. Use fine-grained roles and policies.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$sts = new \Volcengine\Common\Auth\Providers\StsProvider(
    "Your ak", // required
    "Your sk", // required
    "Your role name",  // required
    "Your account id", // required
    "cn-beijing", // optional
    "3600", // optional
    "https", // optional
    "sts.volcengineapi.com", // optional
    '{"Statement":[{"Effect":"Allow","Action":["vpc:CreateVpc"],"Resource":["*"],"Condition":{"StringEquals":{"volc:RequestedRegion":["cn-beijing"]}}}]}' // optional
);

// Optional: tune retry settings. maxRetries means extra retry attempts.
// $sts->setMaxRetries(3)
//     ->setRetryInterval(1);

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $sts->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy, scheme://[user:password@]host:port; Basic auth; empty falls back to Configuration, then proxy environment variables
//     ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM) to verify the STS server certificate; empty uses the system trust store
//     ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only, never in production)

try {
    $result = $sts->getCredentials();
    print_r($result);
} catch (Exception $e) {
    echo 'Exception: ', $e->getMessage(), PHP_EOL;
}

?>
```

### OIDC Credential Provider

`OidcCredentialProvider` obtains temporary credentials via STS AssumeRoleWithOIDC, caches them and refreshes before expiry. The expiry prefers the `Expiration` returned by STS; if the response does not include that field, it falls back to the local `durationSeconds` estimate. We recommend setting `durationSeconds` slightly shorter than your actual STS TTL to absorb network latency and clock skew.

Supported OIDC env vars:

- `VOLCENGINE_OIDC_ROLE_TRN`
- `VOLCENGINE_OIDC_TOKEN_FILE`
- `VOLCENGINE_OIDC_ROLE_SESSION_NAME`
- `VOLCENGINE_OIDC_ROLE_POLICY`
- `VOLCENGINE_OIDC_STS_ENDPOINT`

You can either construct the provider explicitly, or build it from environment variables with `OidcCredentialProvider::fromEnvironment()`.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Volcengine\Common\Auth\Providers\OidcCredentialProvider(
    "trn:iam::1234567890:role/oidc-role",   // roleTrn (required)
    "/var/run/secrets/oidc/token",           // oidcTokenFile (required)
    "credentials-php-demo",                  // roleSessionName (optional)
    null,                                    // rolePolicy (optional)
    "sts.volcengineapi.com"                  // stsEndpoint (optional)
);

// Optional: tune retry settings via fluent setters
// $provider->setSchema('https')       // 'http' or 'https', default 'https'
//          ->setMaxRetries(3)          // extra retry attempts; 0 = no retry, default 3
//          ->setRetryInterval(1);      // seconds between retries, default 1

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy; empty falls back to Configuration, then proxy environment variables
//          ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM); empty uses the system trust store
//          ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only)

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

Environment-based example:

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

### SAML Credential Provider

`SamlCredentialProvider` exchanges a SAML 2.0 assertion (returned by your IdP) for temporary STS credentials via `AssumeRoleWithSAML`. Credentials are cached and auto-refreshed before expiry. The expiry prefers the `Expiration` returned by STS; if the response does not include that field, it falls back to the local `durationSeconds` estimate. We recommend setting `durationSeconds` slightly shorter than your actual STS TTL to absorb network latency and clock skew.

> ⚠️ **Notes**
>
> 1. Least privilege.
> 2. Reasonable TTL; recommended ≤ 1 hour.
> 3. `samlAssertion` is the base64-encoded SAML Response returned by your IdP.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

$provider = new \Volcengine\Common\Auth\Providers\SamlCredentialProvider(
    "YourRoleName",                            // roleName (required)
    "1234567890",                              // account id (required)
    "MyIdp",                                   // SAML provider name (required)
    "BASE64_ENCODED_SAML_RESPONSE_FROM_IDP",   // SAML assertion (required)
    null,                                      // role policy (optional)
    "sts.volcengineapi.com"                    // sts endpoint (optional)
);

// Optional: tune retry settings via fluent setters
// $provider->setSchema('https')       // 'http' or 'https', default 'https'
//          ->setMaxRetries(3)          // extra retry attempts; 0 = no retry, default 3
//          ->setRetryInterval(1);      // seconds between retries, default 1

// Optional: reach STS through a forward proxy and/or customize TLS trust.
// $provider->setProxyUrl('http://user:pass@10.0.0.1:8080') // forward proxy; empty falls back to Configuration, then proxy environment variables
//          ->setCaFile('/path/to/ca.pem')                  // custom CA bundle (PEM); empty uses the system trust store
//          ->setInsecureSkipVerify(false);                 // set true to skip STS TLS verification (debugging only)

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### STS Proxy and TLS (AssumeRole / OIDC / SAML)

`StsProvider`, `OidcCredentialProvider` and `SamlCredentialProvider` share three
optional fluent setters that control how the SDK reaches the STS endpoint. They
are useful when the client sits behind a corporate forward proxy, or when the
proxy performs TLS interception with a private CA.

When one of these providers is installed directly on `Configuration`, the existing
`setProxy()`, `setHttpProxy()` and `setHttpsProxy()` settings are also used for
the STS credential request. The priority is: provider `setProxyUrl()` >
`Configuration::setProxy()` > the HTTP/HTTPS proxy settings > standard proxy
environment variables. This fallback applies to the proxy only; the provider TLS
settings remain independent from the business API TLS settings.

Proxy empty-value behavior matches business API requests. An empty provider
`setProxyUrl()` value does not override Configuration. An effective Configuration
proxy of `null` leaves Guzzle's `proxy` option unset, so environment variables may
apply; `''` explicitly disables proxying. Proxy maps are passed through unchanged:
an empty map or a map that omits the request scheme may fall back to the
corresponding environment variable. An empty string `''` for a scheme (for example,
`['https' => '']`) disables its proxy. A `null` scheme value (for example,
`['https' => null]`) is treated as unset and may fall back to that scheme's
environment proxy.

| Setter | Purpose | Default |
| --- | --- | --- |
| `setProxyUrl($url)` | Forward proxy in the form `scheme://[user:password@]host:port`. Proxy credentials are sent with Basic auth; percent-encode special characters in the username or password as required by RFC 3986. When empty, the SDK falls back to the `Configuration` proxy and then standard `HTTP_PROXY` / `HTTPS_PROXY` / `NO_PROXY` environment variables (handled by Guzzle/curl). | unset (Configuration/env fallback) |
| `setCaFile($path)` | Path to a custom CA bundle (PEM) used to verify the STS server certificate. Use it when the STS/proxy certificate is signed by a private CA that is not in the system trust store. | unset (system trust store) |
| `setInsecureSkipVerify($bool)` | When `true`, skips STS TLS certificate and hostname verification. | `false` |

> ⚠️ **Notes**
>
> 1. `setInsecureSkipVerify(true)` disables certificate validation and exposes the
>    connection to man-in-the-middle attacks. Use it only for debugging; in
>    production trust a private CA via `setCaFile()` instead.
> 2. `setInsecureSkipVerify(true)` takes precedence over `setCaFile()`.
>    If both are set, the CA file must still exist and be readable.
> 3. An invalid provider proxy URL or an unreadable CA file raises an
>    `InvalidArgumentException` when credentials are fetched.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

// Example: AssumeRole through an HTTPS-intercepting corporate proxy that uses a
// private CA. Works the same way on OidcCredentialProvider / SamlCredentialProvider.
$sts = new \Volcengine\Common\Auth\Providers\StsProvider(
    "Your ak",
    "Your sk",
    "Your role name",
    "Your account id",
    "cn-beijing"
);
$sts->setProxyUrl('http://user:pass@10.0.0.1:8080')
    ->setCaFile('/etc/pki/corp-ca.pem');
    // ->setInsecureSkipVerify(true); // debugging only

$result = $sts->getCredentials();
print_r($result);
```

### Environment Variable Credential Provider

`EnvironmentVariableCredentialProvider` reads credentials from:

- `VOLCENGINE_ACCESS_KEY`
- `VOLCENGINE_SECRET_KEY`
- `VOLCENGINE_SESSION_TOKEN` (optional)

It also accepts the legacy fallback env vars used in the implementation:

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

### CLI Config Credential Provider

`CLIConfigCredentialProvider` reads `~/.volcengine/config.json` by default.

- Config path priority: constructor `configPath` > `VOLCENGINE_CLI_CONFIG_FILE` > `~/.volcengine/config.json`
- Profile priority: constructor `profileName` > `VOLCENGINE_PROFILE` / `VOLCSTACK_PROFILE` > `current` in config > `default`

Supported profile modes:

- `ak` or empty (also accepts `session-token` for static STS credentials)
- `ramrolearn` (delegates to `StsProvider`; supports `access-key`, `secret-key`, `role-name`, `account-id`, and optional `region`)
- `oidc` (delegates to `OidcCredentialProvider`)
- `ecsrole` (delegates to `EcsRoleCredentialProvider`)
- `sso` (reads STS credentials from the CLI sso cache; refreshes the access token via OAuth in memory when expired, `refreshCliCredentials()` can refresh and write back the cache; delegates to `SsoCredentialProvider`)
- `console-login` (reads STS credentials from the CLI console-login cache; refreshes via OAuth `refresh_token` in memory when expired, `refreshCliCredentials()` can refresh and write back the cache; delegates to `ConsoleLoginCredentialProvider`)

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

#### Runtime Refresh Behavior (sso / console-login)

For `sso` and `console-login` modes the SDK offers two ways to refresh:

- **Default (`new CLIConfigCredentialProvider()` / default credential chain): refresh in memory only.**
  Every renewal re-reads `~/.volcengine/login/cache/*.json` (console-login) or
  `~/.volcengine/sso/cache/*.json` (SSO). A cached `access_token` outside the
  60-second expiry window is used as is; otherwise the cached `refresh_token`
  is sent to the OAuth `/token` endpoint and the result is kept in memory only.
  No file is written and no lock file is created. SSO then calls Portal
  `GetRoleCredentials` for the STS triple.
- **Explicit refresh (`CLIConfigCredentialProvider::refreshCliCredentials()`): refresh and write back.**
  Intended for command-line tools that reuse CLI credentials: call it at the
  start of each command; an expired `access_token` is refreshed and written
  back, so later processes (including the default mode) reuse it instead of
  refreshing again. The returned `CliRefreshResult` exposes `getCredentials()`,
  `isRefreshed()`, `isPersisted()` and `getPersistError()`. Other modes return
  their credentials with `isRefreshed()` false.
- **Persistent provider (`CLIConfigCredentialProvider::createPersistent()`)**:
  for long-lived credential objects; the first retrieval and every later
  renewal are written back. `getLastPersistError()` returns why the latest
  write-back failed.

Explicit refresh follows the shared cache protocol used by ve and the SDKs of
every language (implementation:
[`CliTokenCacheStore.php`](../src/Common/Auth/Providers/CliTokenCacheStore.php)):

- The OAuth refresh is not locked. The write-back holds `<cache file>.lock`,
  created atomically with `fopen` mode `x`. If the lock exists the write-back
  is skipped without waiting or failing; a lock older than 10 seconds (by
  mtime) is treated as stale, removed and tried once more. The cache is
  re-read after acquiring the lock.
- A removed cache (`ve logout` / `ve sso logout`) is never recreated, and a
  cache already updated by another process is not overwritten. In both cases
  `isPersisted()` is false and `getPersistError()` is null.
- The write-back patches only the refreshed top-level fields of the latest
  on-disk content (console-login: `access_token`, `issued_at`, `expires_in`,
  plus `refresh_token`, `token_type`, `id_token`, `scope` when the server
  returns non-empty values; SSO: `access_token`, `expires_at`, plus
  `refresh_token` when non-empty). All other fields, including unknown fields
  and big integers, keep their original JSON text.
- The file is replaced atomically through a temporary file in the same
  directory (permissions `0600`) and `rename`; the target is never deleted
  first. On PHP 8.1+ the temporary file is `fsync`ed before the rename.
- Right before the rename, the write-back re-checks that the lock is still
  owned by this process and that the cache is byte-identical to the copy
  re-read under the lock; otherwise it skips the write-back (credentials are
  still returned). This narrows, but cannot fully close, the window against a
  concurrent login / logout: in rare timing, a cache may reappear once after
  logout, or one new login may be overwritten; simply run `ve logout` /
  `ve login` again.
- On write-back failures such as an unwritable directory or a full disk,
  `getPersistError()` reports the reason; the returned credentials remain
  usable, the cache is left unchanged and the next process refreshes again.
  Write-back failures never throw.
- SSO writes the OAuth token back before calling Portal `GetRoleCredentials`;
  role STS credentials stay in memory and `config.json` is never written.
- `CliTokenCacheStore::saveTokenCacheFile()` / `removeTokenCacheFile()` are
  meant for login / logout: they remove the lock file first and then write or
  delete the cache without waiting.

Common to both ways:

- **Logout**: once the cache is removed the SDK no longer renews with the
  in-memory `refresh_token`; STS credentials already obtained remain usable
  until they expire.
- **Rejected refresh_token**: when the server rejects the `refresh_token`
  (HTTP 400 `invalid_grant`), the SDK raises an error asking to run `ve login`
  (console-login) or `ve sso login` (SSO). Because every renewal reads the
  latest cache from disk, there is no extra disk-reload retry.

```php
<?php
use Volcengine\Common\Auth\Providers\CLIConfigCredentialProvider;

// default config file; profile: VOLCENGINE_PROFILE > VOLCSTACK_PROFILE > `current` in config > `default`
$result = CLIConfigCredentialProvider::refreshCliCredentials();
if ($result->getPersistError() !== null) {
    // credentials are usable; only the write-back failed
}
$credentials = $result->getCredentials();
echo $credentials['AccessKeyId'];
```

### CLI or Default Credential Provider

`CLIOrDefaultCredentialProvider` selects credentials the same way the `ve` CLI does for a command: a CLI profile when one is selected, otherwise the SDK default credential chain. The selection is made once, in the constructor.

1. The CLI config is read from the constructor `configPath`, else `VOLCENGINE_CLI_CONFIG_FILE`, else `~/.volcengine/config.json` (same as `CLIConfigCredentialProvider`). A missing, unreadable or malformed file (invalid JSON, or a top-level value, `current`, `profiles` or profile entry of the wrong JSON type) is treated as no config, like the CLI.
2. An explicit `profileName` (trimmed, non-empty) must exist in the config; otherwise an `ApiException` with `profile '<name>' not found in config file.` is thrown. Source: `explicit`.
3. Otherwise the profile name is `current` in the config, else `VOLCENGINE_PROFILE`, else `VOLCSTACK_PROFILE` (`current` is checked before the environment variables). If that profile exists it is used (source `current`, `env:VOLCENGINE_PROFILE` or `env:VOLCSTACK_PROFILE`); if it does not, the default credential chain is used.
4. A selected profile is resolved by `CLIConfigCredentialProvider` with the profile name passed explicitly, so credential environment variables such as `VOLCENGINE_ACCESS_KEY` / `VOLCENGINE_SECRET_KEY` do not override it.
5. When no profile is selected, `VOLCENGINE_DISABLE_DEFAULT_CREDENTIALS=true` (exact value) throws an `ApiException`; otherwise `DefaultCredentialProvider` is used (source `default-chain`).

`getProfileName()` returns the selected profile (`null` for the default chain), `getSource()` returns the selection source and `usesDefaultChain()` reports whether the default chain is used. `sso` / `console-login` tokens are refreshed in memory only and no file is written; use `CLIConfigCredentialProvider::refreshCliCredentials()` to refresh and write back the token cache.

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

use Volcengine\Common\Auth\Providers\CLIOrDefaultCredentialProvider;

$provider = new CLIOrDefaultCredentialProvider(); // or new CLIOrDefaultCredentialProvider("prod")
// e.g. "current 'dev'" or "default-chain NULL"
echo $provider->getSource(), ' ', var_export($provider->getProfileName(), true), PHP_EOL;

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### ECS Role Credential Provider

`EcsRoleCredentialProvider` reads temporary credentials from ECS IMDS.

- `roleName` priority: constructor arg > `VOLCENGINE_ECS_METADATA` > auto-detect from IMDS
- disable switch: `VOLCENGINE_ECS_METADATA_DISABLED=true`

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');

// Omit the argument to read VOLCENGINE_ECS_METADATA or auto-detect the role name from IMDS.
$provider = \Volcengine\Common\Auth\Providers\EcsRoleCredentialProvider::create("your-ecs-role-name");

// Optional: tune retry and timeout settings via fluent setters
// $provider->setMaxRetries(3)            // extra retry attempts; 0 = no retry, default 3
//          ->setRetryInterval(1)          // seconds between retries, default 1
//          ->setConnectTimeout(1)         // seconds, default 1
//          ->setReadTimeout(1)            // seconds, default 1
//          ->setExpireBufferSeconds(300); // refresh buffer before expiry, default 300

$config = \Volcengine\Common\Configuration::getDefaultConfiguration()
    ->setRegion("cn-beijing")
    ->setCredentialProvider($provider);
```

### Default Credential Provider

When `ak`, `sk`, and `credentialProvider` are all unset, the SDK automatically uses `DefaultCredentialProvider`. You do not need to configure the chain manually unless you want custom options.

Default chain order:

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

[← Overview](0-Overview.md) | Credentials[(中文)](1-Credentials-zh.md) | [Endpoint →](2-Endpoint.md)
