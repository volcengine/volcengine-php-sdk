<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

/**
 * @internal
 *
 * Refresh / write-back bookkeeping shared by the `console-login` and `sso`
 * delegates of {@see CLIConfigCredentialProvider}. By default the delegates
 * only refresh in memory; write-back happens only when $persist is enabled
 * (see {@see CLIConfigCredentialProvider::refreshCliCredentials()} and
 * {@see CLIConfigCredentialProvider::createPersistent()}).
 */
trait CliTokenCachePersistTrait
{
    /** @var bool write refreshed tokens back to the cache */
    private $persist = false;
    /** @var bool the latest retrieval called OAuth refresh */
    private $lastRefreshed = false;
    /** @var bool the latest refresh was written back to the cache */
    private $lastPersisted = false;
    /** @var ApiException|null why the latest write-back failed */
    private $lastPersistError = null;

    /**
     * @internal
     */
    public function isLastRefreshed()
    {
        return $this->lastRefreshed;
    }

    /**
     * @internal
     */
    public function isLastPersisted()
    {
        return $this->lastPersisted;
    }

    /**
     * @internal
     */
    public function getLastPersistError()
    {
        return $this->lastPersistError;
    }

    private function resetRefreshOutcome()
    {
        $this->lastRefreshed = false;
        $this->lastPersisted = false;
        $this->lastPersistError = null;
    }

    /**
     * persistRefreshedToken writes the refresh result back to the cache per
     * the shared cache protocol ({@see CliTokenCacheStore}). A busy lock, a
     * removed cache or a cache already updated by another process skips the
     * write-back silently; other failures are recorded in lastPersistError.
     * Never throws: the refreshed credentials stay valid either way.
     */
    private function persistRefreshedToken($tokenPath, $baselineJson, array $baselineKeys, array $patch)
    {
        try {
            $result = CliTokenCacheStore::commitRefresh($tokenPath, $baselineJson, $baselineKeys, $patch);
            $this->lastPersisted = $result === CliTokenCacheStore::COMMIT_OK;
        } catch (\Exception $e) {
            $this->recordPersistError($tokenPath, $e);
        } catch (\Throwable $e) {
            // PHP 7+ errors; on PHP 5 this clause never matches.
            $this->recordPersistError($tokenPath, $e);
        }
    }

    private function recordPersistError($tokenPath, $e)
    {
        $error = new ApiException(
            self::PROVIDER_NAME . ": refreshed token could not be saved to {$tokenPath}: " . $e->getMessage()
        );
        $this->lastPersistError = $error->setOriginalError($e);
    }
}
