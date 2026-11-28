<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

class CLIConfigCredentialProvider extends Provider
{
    const PROVIDER_NAME = 'CLIConfigCredentialProvider';

    private $profileName;
    private $configPath;
    private $cachedCredentials;
    private $delegate = null;
    private $persist = false;

    /**
     * By default `sso` / `console-login` tokens are refreshed in memory only and
     * no file is written. Use {@see createPersistent()} or
     * {@see refreshCliCredentials()} to write refreshed tokens back to the cache.
     */
    public function __construct($profileName = null, $configPath = null)
    {
        $this->profileName = $profileName;
        $this->configPath = $configPath;
    }

    /**
     * createPersistent returns a provider that behaves like the constructor,
     * except that `sso` / `console-login` token refreshes (the first one and
     * every later renewal) are written back to the CLI token cache per the
     * shared cache protocol, so ve and other processes can reuse them. Suitable
     * for long-lived credential objects. Write-back failures never affect the
     * returned credentials; see {@see getLastPersistError()}.
     *
     * @param string|null $profileName
     * @param string|null $configPath
     * @return CLIConfigCredentialProvider
     */
    public static function createPersistent($profileName = null, $configPath = null)
    {
        $provider = new self($profileName, $configPath);
        $provider->persist = true;
        return $provider;
    }

    /**
     * refreshCliCredentials resolves the CLI profile once. For `console-login`
     * and `sso` modes an expired access token is refreshed with the cached
     * refresh_token and written back to the token cache (shared cache
     * protocol) for ve and other processes; other modes return their
     * credentials with isRefreshed() false. Intended to be called once at the
     * start of each command of a CLI tool.
     *
     * @param string|null $profileName same as the constructor
     * @param string|null $configPath same as the constructor
     * @return CliRefreshResult
     * @throws ApiException when credentials cannot be resolved (write-back
     *                      failures are reported by CliRefreshResult::getPersistError())
     */
    public static function refreshCliCredentials($profileName = null, $configPath = null)
    {
        $provider = self::createPersistent($profileName, $configPath);
        $credentials = $provider->getCredentials();
        $delegate = $provider->delegate;
        if ($delegate instanceof ConsoleLoginCredentialProvider || $delegate instanceof SsoCredentialProvider) {
            return new CliRefreshResult(
                $credentials,
                $delegate->isLastRefreshed(),
                $delegate->isLastPersisted(),
                $delegate->getLastPersistError()
            );
        }
        return new CliRefreshResult($credentials, false, false, null);
    }

    /**
     * getLastPersistError returns why the latest token cache write-back
     * failed; null when it succeeded, was skipped (another process holds the
     * lock, the cache was removed or already updated), nothing was refreshed,
     * or the mode is not `sso` / `console-login`.
     *
     * @return ApiException|null
     */
    public function getLastPersistError()
    {
        $delegate = $this->delegate;
        if ($delegate instanceof ConsoleLoginCredentialProvider || $delegate instanceof SsoCredentialProvider) {
            return $delegate->getLastPersistError();
        }
        return null;
    }

    public function getCredentials()
    {
        if ($this->delegate !== null) {
            return $this->delegate->getCredentials();
        }

        if ($this->cachedCredentials !== null) {
            return $this->cachedCredentials;
        }

        $loaded = $this->loadFromConfig();

        if ($this->delegate !== null) {
            return $this->delegate->getCredentials();
        }

        $this->cachedCredentials = $loaded;
        return $this->cachedCredentials;
    }

    public function invalidateCredentials()
    {
        $this->cachedCredentials = null;
        if ($this->delegate !== null && is_callable([$this->delegate, 'invalidateCredentials'])) {
            $this->delegate->invalidateCredentials();
        }
    }

    private function loadFromConfig()
    {
        $configPath = $this->resolveConfigPath();

        if (!file_exists($configPath)) {
            throw new ApiException(
                self::PROVIDER_NAME . ': config file not found: ' . $configPath
            );
        }

        $content = @file_get_contents($configPath);
        if ($content === false) {
            throw new ApiException(
                self::PROVIDER_NAME . ': failed to read config file: ' . $configPath
            );
        }

        $config = json_decode($content, true);
        if (!is_array($config)) {
            throw new ApiException(
                self::PROVIDER_NAME . ': failed to parse config JSON: ' . $configPath
            );
        }

        $profile = $this->resolveProfile($config);

        if (!isset($config['profiles']) || !is_array($config['profiles'])) {
            throw new ApiException(
                self::PROVIDER_NAME . ": 'profiles' section not found in config"
            );
        }

        if (!isset($config['profiles'][$profile])) {
            throw new ApiException(
                self::PROVIDER_NAME . ": profile '{$profile}' not found in config"
            );
        }

        $profileData = $config['profiles'][$profile];
        $mode = isset($profileData['mode']) ? $profileData['mode'] : '';

        return $this->loadByMode($mode, $profileData, $profile, $config);
    }

    private function loadByMode($mode, $profileData, $profile, $config = [])
    {
        $mode = strtolower(trim($mode));
        switch ($mode) {
            case '':
            case 'ak':
                $ak = isset($profileData['access-key']) ? trim($profileData['access-key']) : '';
                $sk = isset($profileData['secret-key']) ? trim($profileData['secret-key']) : '';
                $sessionToken = isset($profileData['session-token']) ? trim($profileData['session-token']) : '';

                if (empty($ak) || empty($sk)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": access-key and secret-key not found in profile '{$profile}'"
                    );
                }

                return [
                    'AccessKeyId' => $ak,
                    'SecretAccessKey' => $sk,
                    'SessionToken' => $sessionToken,
                    'ProviderName' => self::PROVIDER_NAME,
                ];

            // 'iamrole' is the canonical AssumeRole mode; 'ramrolearn' is the legacy name,
            // still accepted for compatibility with identical behavior.
            case 'iamrole':
            case 'ramrolearn':
                $ak = isset($profileData['access-key']) ? trim($profileData['access-key']) : '';
                $sk = isset($profileData['secret-key']) ? trim($profileData['secret-key']) : '';
                $roleName = isset($profileData['role-name']) ? trim($profileData['role-name']) : '';
                $accountId = isset($profileData['account-id']) ? trim($profileData['account-id']) : '';
                $region = isset($profileData['region']) ? trim($profileData['region']) : '';
                if (empty($region)) {
                    $region = 'cn-beijing';
                }

                if (empty($ak) || empty($sk) || empty($roleName) || empty($accountId)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": access-key, secret-key, role-name, and account-id are all required for iamrole mode in profile '{$profile}'"
                    );
                }

                $this->delegate = new StsProvider($ak, $sk, $roleName, $accountId, $region);
                return null;

            case 'oidc':
                $oidcTokenFile = isset($profileData['oidc-token-file']) ? trim($profileData['oidc-token-file']) : '';
                $roleTrn = isset($profileData['role-trn']) ? trim($profileData['role-trn']) : '';

                if (empty($oidcTokenFile) || empty($roleTrn)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": oidc-token-file and role-trn are required for OIDC mode in profile '{$profile}'"
                    );
                }

                $this->delegate = new OidcCredentialProvider($roleTrn, $oidcTokenFile);
                return null;

            case 'ecsrole':
                $roleName = isset($profileData['role-name']) ? trim($profileData['role-name']) : '';

                if (empty($roleName)) {
                    throw new ApiException(
                        self::PROVIDER_NAME . ": role-name is required for EcsRole mode in profile '{$profile}'"
                    );
                }

                $this->delegate = EcsRoleCredentialProvider::create($roleName);
                return null;

            case 'sso':
                $cacheDir = $this->resolveSsoCacheDir();
                $this->delegate = new SsoCredentialProvider($profileData, $profile, $config, $cacheDir, $this->persist);
                return null;

            case 'console-login':
                $cacheDir = $this->resolveLoginCacheDir();
                $this->delegate = new ConsoleLoginCredentialProvider($profileData, $profile, $cacheDir, $this->persist);
                return null;

            default:
                throw new ApiException(
                    self::PROVIDER_NAME . ': unsupported mode: ' . $mode
                );
        }
    }

    private function resolveConfigPath()
    {
        if (!empty($this->configPath)) {
            return $this->configPath;
        }
        $envPath = getenv('VOLCENGINE_CLI_CONFIG_FILE');
        if ($envPath !== false && $envPath !== '') {
            return $envPath;
        }

        $home = $this->getHomeDir();
        return $home . DIRECTORY_SEPARATOR . '.volcengine' . DIRECTORY_SEPARATOR . 'config.json';
    }

    private function resolveProfile($config)
    {
        // Priority: constructor param > env var > "current" field in config > "default"
        if (!empty($this->profileName)) {
            return $this->profileName;
        }

        $envProfile = getenv('VOLCENGINE_PROFILE');
        if ($envProfile !== false && $envProfile !== '') {
            return $envProfile;
        }

        $envProfile = getenv('VOLCSTACK_PROFILE');
        if ($envProfile !== false && $envProfile !== '') {
            return $envProfile;
        }

        if (isset($config['current']) && !empty($config['current'])) {
            return $config['current'];
        }

        return 'default';
    }

    private function resolveSsoCacheDir()
    {
        $configPath = $this->resolveConfigPath();
        $configDir = dirname($configPath);
        return $configDir . DIRECTORY_SEPARATOR . 'sso' . DIRECTORY_SEPARATOR . 'cache';
    }

    private function resolveLoginCacheDir()
    {
        $envPath = getenv('VOLCENGINE_LOGIN_CACHE_DIRECTORY');
        if ($envPath !== false && $envPath !== '') {
            return $envPath;
        }

        $configPath = $this->resolveConfigPath();
        $configDir = dirname($configPath);
        return $configDir . DIRECTORY_SEPARATOR . 'login' . DIRECTORY_SEPARATOR . 'cache';
    }

    private function getHomeDir()
    {
        if (isset($_SERVER['HOME'])) {
            return $_SERVER['HOME'];
        }
        if (isset($_SERVER['HOMEDRIVE']) && isset($_SERVER['HOMEPATH'])) {
            return $_SERVER['HOMEDRIVE'] . $_SERVER['HOMEPATH'];
        }
        return getenv('HOME') ?: '';
    }
}
