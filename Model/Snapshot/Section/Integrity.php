<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Model\Config;
use Byte8\PlentyItem\Api\ItemMappingIntegrityCheckServiceInterface;
use Byte8\PlentyOrder\Api\OrderIntegrityCheckServiceInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * The connector's own integrity checks, in machine-readable form: item and
 * variation mapping (catalog_product_entity vs plenty_item_entity vs
 * plenty_variation_entity, products sharing one variation) and order
 * integrity (duplicate or missing PlentyONE orders, last 7 days). Both
 * services read the local database only; nothing is requested from PlentyONE.
 */
class Integrity extends AbstractSection
{
    private const SAMPLE_ROWS = 25;
    private const ORDER_DAYS = 7;

    public function __construct(
        ResourceConnection $resourceConnection,
        Config $config,
        private readonly ItemMappingIntegrityCheckServiceInterface $itemIntegrity,
        private readonly OrderIntegrityCheckServiceInterface $orderIntegrity
    ) {
        parent::__construct($resourceConnection, $config);
    }

    public function getCode(): string
    {
        return 'integrity';
    }

    public function collect(FiltersInterface $filters): array
    {
        if (!$this->config->includeIntegrity()) {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'item' => $this->itemCheck(),
            'order' => $this->orderCheck(),
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        $needle = $filters->getSku() ?? $filters->getOrder();
        if ($needle === null) {
            return $data;
        }

        foreach (['item', 'order'] as $kind) {
            foreach ($data[$kind]['samples'] ?? [] as $key => $rows) {
                $data[$kind]['samples'][$key] = array_values(array_filter(
                    $rows,
                    static fn ($row) => stripos(json_encode($row) ?: '', $needle) !== false
                ));
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemCheck(): array
    {
        $start = microtime(true);
        try {
            $results = $this->itemIntegrity->checkAll();
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }

        $counts = [];
        $samples = [];
        foreach ($results as $key => $value) {
            if (is_array($value)) {
                $counts[$key] = count($value);
                $samples[$key] = array_slice(array_values($value), 0, self::SAMPLE_ROWS);
            }
        }

        return [
            'total' => (int) ($results['total_issue_count'] ?? array_sum($counts)),
            'counts' => $counts,
            'samples' => $samples,
            'command' => 'bin/magento plenty:item:check-integrity',
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderCheck(): array
    {
        $start = microtime(true);
        $dateFrom = (new \DateTimeImmutable(sprintf('-%d days', self::ORDER_DAYS), new \DateTimeZone('UTC')))->format('Y-m-d');
        try {
            $results = $this->orderIntegrity->checkAll($dateFrom, null);
            $plenty = $results['plenty_issues'] ?? [];
            $sales = $results['sales_order_issues'] ?? [];
            $total = $this->orderIntegrity->getTotalAffectedOrders($plenty, $sales);
        } catch (\Throwable $e) {
            return ['date_from' => $dateFrom, 'error' => $e->getMessage()];
        }

        return [
            'date_from' => $dateFrom,
            'total' => (int) $total,
            'counts' => ['plenty_issues' => count($plenty), 'sales_order_issues' => count($sales)],
            'samples' => [
                'plenty_issues' => array_slice($plenty, 0, self::SAMPLE_ROWS, true),
                'sales_order_issues' => array_slice($sales, 0, self::SAMPLE_ROWS, true),
            ],
            'command' => sprintf('bin/magento plenty:order:check-integrity --date-from=%s --skip-collect', $dateFrom),
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }
}
