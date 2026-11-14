<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Cron\Backend;

use Byte8\Core\Logger\LogProcessorInterface;
use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Api\SnapshotManagementInterface;
use Byte8\PlentyHorizon\Model\Config;
use Monolog\Logger;

/**
 * Scheduled snapshot refresh. Failures are logged, never thrown, so the
 * byte8_profile cron group keeps running.
 */
class RefreshSnapshot
{
    public function __construct(
        private readonly SnapshotManagementInterface $snapshotManagement,
        private readonly Config $config,
        private readonly LogProcessorInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!$this->config->isEnabled()) {
            return;
        }

        try {
            $this->snapshotManagement->refresh(SnapshotInterface::SOURCE_CRON);
        } catch (\Throwable $e) {
            $this->logger->execute(
                'Diagnostic snapshot refresh failed: ' . $e->getMessage(),
                ['exception' => get_class($e)],
                Logger::ERROR
            );
        }
    }
}
