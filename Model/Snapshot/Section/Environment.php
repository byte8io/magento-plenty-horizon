<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Model\Config;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Module\FullModuleList;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Module\PackageInfo;

/**
 * Versions and runtime facts: Magento, PHP, database, every Byte8 module
 * with its composer version, and Byte8 modules present but disabled.
 */
class Environment extends AbstractSection
{
    public function __construct(
        ResourceConnection $resourceConnection,
        Config $config,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly State $appState,
        private readonly ModuleListInterface $moduleList,
        private readonly FullModuleList $fullModuleList,
        private readonly PackageInfo $packageInfo
    ) {
        parent::__construct($resourceConnection, $config);
    }

    public function getCode(): string
    {
        return 'environment';
    }

    public function collect(FiltersInterface $filters): array
    {
        try {
            $mode = $this->appState->getMode();
        } catch (\Throwable) {
            $mode = 'unknown';
        }

        $isByte8 = static fn (string $name): bool => str_starts_with($name, 'Byte8_');
        $enabled = array_values(array_filter($this->moduleList->getNames(), $isByte8));
        $all = array_values(array_filter($this->fullModuleList->getNames(), $isByte8));

        $modules = [];
        foreach ($enabled as $name) {
            $modules[$name] = [
                'package' => $this->packageInfo->getPackageName($name) ?: null,
                'version' => $this->packageInfo->getVersion($name) ?: null,
            ];
        }
        ksort($modules);

        try {
            $dbVersion = (string) $this->getConnection()->fetchOne('SELECT VERSION()');
        } catch (\Throwable) {
            $dbVersion = null;
        }

        return [
            'magento' => [
                'version' => $this->productMetadata->getVersion(),
                'edition' => $this->productMetadata->getEdition(),
                'mode' => $mode,
            ],
            'php' => PHP_VERSION,
            'database' => $dbVersion,
            'timezone' => date_default_timezone_get(),
            'byte8_modules' => $modules,
            'disabled_byte8_modules' => array_values(array_diff($all, $enabled)),
        ];
    }
}
