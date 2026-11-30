<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

/**
 * CLIOrDefaultCredentialProvider selects credentials the same way the ve CLI
 * does for each command: a CLI profile when one is selected, otherwise the
 * SDK default credential chain.
 *
 * Selection (done once, in the constructor):
 *
 *   1. The CLI config is read from the constructor `configPath`, else
 *      `VOLCENGINE_CLI_CONFIG_FILE`, else `~/.volcengine/config.json` (the same
 *      path as {@see CLIConfigCredentialProvider}). A missing, unreadable or
 *      malformed config file (invalid JSON, or a top-level / `current` /
 *      `profiles` / profile entry of the wrong JSON type) is treated as no
 *      config, like the ve CLI.
 *   2. An explicit `profileName` (trimmed, non-empty) must exist in the config,
 *      otherwise an {@see ApiException} is thrown; source `explicit`.
 *   3. Otherwise the candidate name is `current` in the config, else
 *      `VOLCENGINE_PROFILE`, else `VOLCSTACK_PROFILE` (sources `current`,
 *      `env:VOLCENGINE_PROFILE`, `env:VOLCSTACK_PROFILE`). If that profile
 *      exists it is used; if not, the default chain is used.
 *   4. A selected profile is resolved by {@see CLIConfigCredentialProvider}
 *      with the profile name passed explicitly, so credential environment
 *      variables (for example `VOLCENGINE_ACCESS_KEY`) do not override it.
 *   5. Without a profile, `VOLCENGINE_DISABLE_DEFAULT_CREDENTIALS=true` throws
 *      an {@see ApiException}; otherwise {@see DefaultCredentialProvider} is used
 *      (source `default-chain`).
 *
 * Credentials are only refreshed in memory; this provider never writes any
 * file. Use {@see CLIConfigCredentialProvider::refreshCliCredentials()} to
 * refresh and write back the CLI token cache.
 */
class CLIOrDefaultCredentialProvider extends Provider
{
    const PROVIDER_NAME = 'CLIOrDefaultCredentialProvider';

    const SOURCE_EXPLICIT = 'explicit';
    const SOURCE_CURRENT = 'current';
    const SOURCE_DEFAULT_CHAIN = 'default-chain';

    const DISABLE_DEFAULT_CREDENTIALS_ENV = 'VOLCENGINE_DISABLE_DEFAULT_CREDENTIALS';

    /** Profile environment variables, in the order the ve CLI checks them. */
    private static $profileEnvNames = ['VOLCENGINE_PROFILE', 'VOLCSTACK_PROFILE'];

    private $profileName = null;
    private $source;
    private $delegate;

    /**
     * @param string|null $profileName explicit CLI profile; must exist in the config
     * @param string|null $configPath CLI config file path
     * @throws ApiException when the explicit profile does not exist, or no
     *                      profile is selected and the default chain is disabled
     */
    public function __construct($profileName = null, $configPath = null)
    {
        $configPath = self::resolveConfigPath($configPath);
        $config = self::loadConfig($configPath);

        $explicit = $profileName === null ? '' : trim((string) $profileName);
        if ($explicit !== '') {
            if (!self::hasProfile($config, $explicit)) {
                throw new ApiException("profile '{$explicit}' not found in config file.");
            }
            $this->useProfile($explicit, self::SOURCE_EXPLICIT, $configPath);
            return;
        }

        list($name, $source) = self::defaultProfileNameWithSource($config);
        if ($name !== '' && self::hasProfile($config, $name)) {
            $this->useProfile($name, $source, $configPath);
            return;
        }

        if (getenv(self::DISABLE_DEFAULT_CREDENTIALS_ENV) === 'true') {
            throw new ApiException(
                self::PROVIDER_NAME . ': no profile configured and default credential chain is disabled ('
                . self::DISABLE_DEFAULT_CREDENTIALS_ENV . '=true)'
            );
        }
        $this->source = self::SOURCE_DEFAULT_CHAIN;
        $this->delegate = new DefaultCredentialProvider();
    }

    public function getCredentials()
    {
        return $this->delegate->getCredentials();
    }

    /**
     * Returns the selected CLI profile name, or null when the default
     * credential chain is used.
     *
     * @return string|null
     */
    public function getProfileName()
    {
        return $this->profileName;
    }

    /**
     * Returns where the selection came from: `explicit`, `current`,
     * `env:VOLCENGINE_PROFILE`, `env:VOLCSTACK_PROFILE` or `default-chain`.
     *
     * @return string
     */
    public function getSource()
    {
        return $this->source;
    }

    /**
     * Whether the SDK default credential chain is used (no CLI profile selected).
     *
     * @return bool
     */
    public function usesDefaultChain()
    {
        return $this->source === self::SOURCE_DEFAULT_CHAIN;
    }

    private function useProfile($name, $source, $configPath)
    {
        $this->profileName = $name;
        $this->source = $source;
        $this->delegate = new CLIConfigCredentialProvider($name, $configPath);
    }

    /**
     * Same order as the ve CLI: `current` in the config first, then the
     * profile environment variables. Empty values are skipped.
     *
     * @return array [name, source]; name is '' when nothing is configured
     */
    private static function defaultProfileNameWithSource($config)
    {
        if ($config !== null && isset($config['current']) && $config['current'] !== '') {
            return [$config['current'], self::SOURCE_CURRENT];
        }
        foreach (self::$profileEnvNames as $envName) {
            $value = getenv($envName);
            if ($value !== false && $value !== '') {
                return [$value, 'env:' . $envName];
            }
        }
        return ['', self::SOURCE_DEFAULT_CHAIN];
    }

    private static function hasProfile($config, $name)
    {
        return $config !== null
            && isset($config['profiles'])
            && is_array($config['profiles'])
            && isset($config['profiles'][$name])
            && is_array($config['profiles'][$name]);
    }

    /**
     * Reads the CLI config. Returns null for a missing, unreadable or
     * malformed file.
     *
     * @return array|null
     */
    private static function loadConfig($configPath)
    {
        if (!is_file($configPath)) {
            return null;
        }
        $content = @file_get_contents($configPath);
        if ($content === false) {
            return null;
        }
        // Decode as objects first to check the JSON types the CLI expects.
        $object = json_decode($content);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        if ($object === null) {
            // JSON `null`: an empty config.
            return [];
        }
        if (!is_object($object)) {
            return null;
        }
        if (isset($object->current) && !is_string($object->current)) {
            return null;
        }
        if (isset($object->profiles)) {
            if (!is_object($object->profiles)) {
                return null;
            }
            foreach (get_object_vars($object->profiles) as $profile) {
                if ($profile !== null && !is_object($profile)) {
                    return null;
                }
            }
        }
        $config = json_decode($content, true);
        return is_array($config) ? $config : [];
    }

    /**
     * Same config path resolution as {@see CLIConfigCredentialProvider}.
     */
    private static function resolveConfigPath($configPath)
    {
        if (!empty($configPath)) {
            return $configPath;
        }
        $envPath = getenv('VOLCENGINE_CLI_CONFIG_FILE');
        if ($envPath !== false && $envPath !== '') {
            return $envPath;
        }
        return self::getHomeDir() . DIRECTORY_SEPARATOR . '.volcengine' . DIRECTORY_SEPARATOR . 'config.json';
    }

    private static function getHomeDir()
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
