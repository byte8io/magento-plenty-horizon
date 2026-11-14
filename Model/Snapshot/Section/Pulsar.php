<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;

/**
 * The current Pulsar health checks (cron, indexers, queues, logs, ...) when
 * byte8/module-pulsar is installed. Pulsar stores nothing locally: its
 * module runs the collectors on demand for the Pulsar service, so this
 * section runs them the same way. Alert history stays in the Pulsar service.
 *
 * The Pulsar module is optional, so its classes cannot appear in a
 * constructor signature (DI compilation would fail without it). The health
 * check is resolved by class name through the object manager instead.
 */
class Pulsar extends AbstractSection
{
    private const MODULE = 'Byte8_Pulsar';
    private const HEALTH_CHECK_CLASS = 'Byte8\Pulsar\Model\HealthCheck';

    public function __construct(
        ResourceConnection $resourceConnection,
        Config $config,
        private readonly Manager $moduleManager,
        private readonly ObjectManagerInterface $objectManager
    ) {
        parent::__construct($resourceConnection, $config);
    }

    public function getCode(): string
    {
        return 'pulsar';
    }

    public function collect(FiltersInterface $filters): array
    {
        if (!$this->config->includePulsar()) {
            return ['enabled' => false];
        }

        if (!$this->moduleManager->isEnabled(self::MODULE) || !class_exists(self::HEALTH_CHECK_CLASS)) {
            return ['enabled' => true, 'installed' => false];
        }

        try {
            $health = $this->objectManager->get(self::HEALTH_CHECK_CLASS)->check();
        } catch (\Throwable $e) {
            return ['enabled' => true, 'installed' => true, 'error' => $e->getMessage()];
        }

        return [
            'enabled' => true,
            'installed' => true,
            'status' => $health['status'] ?? null,
            'timestamp' => $health['timestamp'] ?? null,
            'module_version' => $health['version'] ?? null,
            'checks' => $health['checks'] ?? [],
        ];
    }
}
