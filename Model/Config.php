<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Config
{
    public const XML_PATH_ENABLED = 'byte8_plenty_horizon/general/enabled';
    public const XML_PATH_CRON_EXPR = 'byte8_plenty_horizon/snapshot/cron_expr';
    public const XML_PATH_RETENTION = 'byte8_plenty_horizon/snapshot/retention';
    public const XML_PATH_HISTORY_HOURS = 'byte8_plenty_horizon/snapshot/history_hours';
    public const XML_PATH_HISTORY_LIMIT = 'byte8_plenty_horizon/snapshot/history_limit';
    public const XML_PATH_ERROR_LIMIT = 'byte8_plenty_horizon/snapshot/error_limit';
    public const XML_PATH_API_ERROR_LIMIT = 'byte8_plenty_horizon/snapshot/api_error_limit';
    public const XML_PATH_LOG_FILE = 'byte8_plenty_horizon/snapshot/log_file';
    public const XML_PATH_INCLUDE_INTEGRITY = 'byte8_plenty_horizon/snapshot/include_integrity';
    public const XML_PATH_INCLUDE_PULSAR = 'byte8_plenty_horizon/snapshot/include_pulsar';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    public function getRetention(): int
    {
        return max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_RETENTION));
    }

    public function getHistoryHours(): int
    {
        return max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_HISTORY_HOURS));
    }

    public function getHistoryLimit(): int
    {
        return max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_HISTORY_LIMIT));
    }

    public function getErrorLimit(): int
    {
        return max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_ERROR_LIMIT));
    }

    public function getApiErrorLimit(): int
    {
        return max(1, (int) $this->scopeConfig->getValue(self::XML_PATH_API_ERROR_LIMIT));
    }

    /**
     * Relative to the Magento root.
     */
    public function getLogFile(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::XML_PATH_LOG_FILE)) ?: 'var/log/byte8/core.log';
    }

    public function includeIntegrity(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_INCLUDE_INTEGRITY);
    }

    public function includePulsar(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_INCLUDE_PULSAR);
    }
}
