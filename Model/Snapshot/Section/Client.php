<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyCore\Model\ClientConfigInterface;
use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Model\Config;
use Magento\Framework\App\ResourceConnection;

/**
 * The PlentyONE connection as the connector sees it: URL, ids, token age and
 * debug switches, plus the age of the locally cached reference data. Never
 * the credentials or the tokens themselves, only whether they are present.
 */
class Client extends AbstractSection
{
    public function __construct(
        ResourceConnection $resourceConnection,
        Config $config,
        private readonly ClientConfigInterface $clientConfig
    ) {
        parent::__construct($resourceConnection, $config);
    }

    public function getCode(): string
    {
        return 'client';
    }

    public function collect(FiltersInterface $filters): array
    {
        $safe = static function (callable $getter): mixed {
            try {
                return $getter();
            } catch (\Throwable) {
                return null;
            }
        };

        $tokenUpdatedAt = $safe(fn () => $this->clientConfig->getTokenLastUpdatedAt());
        $expiresIn = $safe(fn () => $this->clientConfig->getTokenExpiresIn());
        $tokenAge = $this->ageSeconds(is_string($tokenUpdatedAt) ? $tokenUpdatedAt : null);

        return [
            'name' => $safe(fn () => $this->clientConfig->getName()),
            'url' => $safe(fn () => $this->clientConfig->getUrl()),
            'client_id' => $safe(fn () => $this->clientConfig->getClientId()),
            'user_id' => $safe(fn () => $this->clientConfig->getUserId()),
            'store_id' => $safe(fn () => $this->clientConfig->getStoreId()),
            'has_username' => (bool) $safe(fn () => $this->clientConfig->getUsername()),
            'has_password' => (bool) $safe(fn () => $this->clientConfig->getPassword()),
            'has_access_token' => (bool) $safe(fn () => $this->clientConfig->getAccessToken()),
            'has_refresh_token' => (bool) $safe(fn () => $this->clientConfig->getRefreshToken()),
            'token_type' => $safe(fn () => $this->clientConfig->getTokenType()),
            'token_expires_in' => $expiresIn,
            'token_last_updated_at' => $tokenUpdatedAt,
            'token_age_seconds' => $tokenAge,
            'token_expired' => $tokenAge !== null && $expiresIn ? $tokenAge >= (int) $expiresIn : null,
            'concurrent_sessions' => $safe(fn () => $this->clientConfig->getConcurrentSessions()),
            'max_concurrent_sessions' => $safe(fn () => $this->clientConfig->getMaxConcurrentSessions()),
            'api_debug_mode' => $safe(fn () => $this->clientConfig->isApiDebugMode()),
            'api_verbose_mode' => $safe(fn () => $this->clientConfig->isApiVerboseMode()),
            'reference_cache' => $this->getReferenceCache(),
        ];
    }

    /**
     * Locally cached PlentyONE reference data (referrers, warehouses, statuses,
     * ...) by source: how many rows and when they were last collected. Stale
     * caches explain most "my new status is not in the dropdown" tickets.
     *
     * @return array<string, array{rows: int, last_collected_at: ?string, age_seconds: ?int}>
     */
    private function getReferenceCache(): array
    {
        if (!$this->tableExists('plenty_client_config')) {
            return [];
        }

        $select = $this->getConnection()->select()
            ->from($this->table('plenty_client_config'), [
                'config_source',
                'rows' => 'COUNT(*)',
                'last_collected_at' => 'MAX(collected_at)',
            ])
            ->group('config_source')
            ->order('config_source');

        $result = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            $result[(string) $row['config_source']] = [
                'rows' => (int) $row['rows'],
                'last_collected_at' => $row['last_collected_at'],
                'age_seconds' => $this->ageSeconds($row['last_collected_at']),
            ];
        }

        return $result;
    }
}
