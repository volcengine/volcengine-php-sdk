<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

/**
 * Result of {@see CLIConfigCredentialProvider::refreshCliCredentials()}.
 */
class CliRefreshResult
{
    private $credentials;
    private $refreshed;
    private $persisted;
    private $persistError;

    /**
     * @param array $credentials credential array (AccessKeyId, SecretAccessKey, SessionToken, ProviderName)
     * @param bool $refreshed
     * @param bool $persisted
     * @param ApiException|null $persistError
     */
    public function __construct($credentials, $refreshed, $persisted, $persistError)
    {
        $this->credentials = $credentials;
        $this->refreshed = (bool) $refreshed;
        $this->persisted = (bool) $persisted;
        $this->persistError = $persistError;
    }

    /**
     * Usable credentials, in the same format as Provider::getCredentials().
     *
     * @return array
     */
    public function getCredentials()
    {
        return $this->credentials;
    }

    /**
     * Whether OAuth refresh was called; false when the cached token was still
     * valid or the profile mode does not use a token cache.
     *
     * @return bool
     */
    public function isRefreshed()
    {
        return $this->refreshed;
    }

    /**
     * Whether the refresh result was written back to the token cache.
     *
     * @return bool
     */
    public function isPersisted()
    {
        return $this->persisted;
    }

    /**
     * Why the write-back failed (e.g. directory not writable, disk full). The
     * credentials remain usable and the next process refreshes again. Null when
     * the write-back succeeded, or was skipped because another process holds
     * the lock, the cache was removed by logout or already updated by another
     * process.
     *
     * @return ApiException|null
     */
    public function getPersistError()
    {
        return $this->persistError;
    }
}
