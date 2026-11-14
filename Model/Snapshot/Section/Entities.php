<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * The PlentyONE mirror tables (items, variations, orders, stock, customers,
 * categories): row counts by status, when each was last collected, and the
 * latest rows in an error state with their messages. Plus the product
 * mapping ratio in catalog_product_entity.
 *
 * Customer rows are reduced to ids and status; names and e-mails never enter
 * the bundle.
 */
class Entities extends AbstractSection
{
    /** @var array<string, array{columns: string[], message: bool, identifiers: string[]}> */
    private const TABLES = [
        'plenty_item_entity' => [
            'columns' => ['entity_id', 'variation_id', 'product_id', 'status', 'processed_at', 'updated_at', 'collected_at'],
            'message' => true,
            'identifiers' => [],
        ],
        'plenty_variation_entity' => [
            'columns' => ['entity_id', 'parent_id', 'main_variation_id', 'number', 'sku', 'is_main', 'is_active', 'status', 'updated_at', 'collected_at'],
            'message' => false,
            'identifiers' => ['number', 'sku'],
        ],
        'plenty_order_entity' => [
            'columns' => ['entity_id', 'order_id', 'increment_id', 'status', 'type_id', 'status_id', 'status_name', 'status_lock', 'plenty_id', 'updated_at', 'collected_at'],
            'message' => true,
            'identifiers' => ['increment_id', 'order_id'],
        ],
        'plenty_stock_entity' => [
            'columns' => ['entity_id', 'variation_id', 'product_id', 'sku', 'warehouse_id', 'status', 'stock_physical', 'stock_net', 'processed_at', 'updated_at', 'collected_at'],
            'message' => true,
            'identifiers' => ['sku'],
        ],
        'plenty_customer_entity' => [
            'columns' => ['entity_id', 'customer_id', 'plenty_id', 'type_id', 'status', 'updated_at', 'collected_at'],
            'message' => true,
            'identifiers' => [],
        ],
        'plenty_category_entity' => [
            'columns' => ['entity_id', 'category_id', 'parent_id', 'status', 'updated_at', 'collected_at'],
            'message' => true,
            'identifiers' => [],
        ],
    ];

    public function getCode(): string
    {
        return 'entities';
    }

    public function collect(FiltersInterface $filters): array
    {
        $tables = [];
        foreach (self::TABLES as $tableName => $spec) {
            if (!$this->tableExists($tableName)) {
                $tables[$tableName] = ['installed' => false];
                continue;
            }
            $tables[$tableName] = $this->describeTable($tableName, $spec);
        }

        return [
            'tables' => $tables,
            'product_mapping' => $this->productMapping(),
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        $sku = $filters->getSku();
        $order = $filters->getOrder();
        if ($sku === null && $order === null) {
            return $data;
        }

        foreach ($data['tables'] ?? [] as $tableName => $table) {
            if (empty($table['problems'])) {
                continue;
            }
            $identifiers = self::TABLES[$tableName]['identifiers'] ?? [];
            $data['tables'][$tableName]['problems'] = array_values(array_filter(
                $table['problems'],
                static function (array $row) use ($identifiers, $sku, $order): bool {
                    foreach ($identifiers as $column) {
                        $value = (string) ($row[$column] ?? '');
                        if ($sku !== null && strcasecmp($value, $sku) === 0) {
                            return true;
                        }
                        if ($order !== null && $value === $order) {
                            return true;
                        }
                    }
                    return false;
                }
            ));
        }

        return $data;
    }

    /**
     * @param array{columns: string[], message: bool, identifiers: string[]} $spec
     * @return array<string, mixed>
     */
    private function describeTable(string $tableName, array $spec): array
    {
        $connection = $this->getConnection();
        $table = $this->table($tableName);
        $describe = $connection->describeTable($table);
        $columns = array_values(array_filter($spec['columns'], static fn (string $c) => isset($describe[$c])));
        $counts = $this->countByStatus($tableName);

        $timestamps = $connection->fetchRow(
            $connection->select()->from($table, [
                'rows' => 'COUNT(*)',
                'last_collected_at' => isset($describe['collected_at']) ? 'MAX(collected_at)' : 'NULL',
                'last_updated_at' => isset($describe['updated_at']) ? 'MAX(updated_at)' : 'NULL',
            ])
        ) ?: [];

        $problems = [];
        if (in_array('status', $columns, true)) {
            $select = $connection->select()
                ->from($table, array_merge($columns, $spec['message'] && isset($describe['message']) ? ['message'] : []))
                ->where('status IN (?)', self::PROBLEM_STATUSES)
                ->order((isset($describe['updated_at']) ? 'updated_at' : 'entity_id') . ' DESC')
                ->limit($this->config->getErrorLimit());
            foreach ($connection->fetchAll($select) as $row) {
                if (array_key_exists('message', $row)) {
                    $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message']), 5);
                    unset($row['message']);
                }
                $problems[] = $row;
            }
        }

        return [
            'installed' => true,
            'rows' => (int) ($timestamps['rows'] ?? 0),
            'counts' => $counts,
            'problem_count' => $this->sumProblemStatuses($counts),
            'last_collected_at' => $timestamps['last_collected_at'] ?? null,
            'last_collected_age_seconds' => $this->ageSeconds($timestamps['last_collected_at'] ?? null),
            'last_updated_at' => $timestamps['last_updated_at'] ?? null,
            'problems' => $problems,
        ];
    }

    /**
     * @return array<string, int|null>
     */
    private function productMapping(): array
    {
        $connection = $this->getConnection();
        $table = $this->table('catalog_product_entity');
        $describe = $connection->describeTable($table);
        if (!isset($describe['plenty_variation_id'])) {
            return ['mapping_columns_present' => 0];
        }

        $row = $connection->fetchRow(
            $connection->select()->from($table, [
                'total' => 'COUNT(*)',
                'mapped' => 'SUM(plenty_variation_id IS NOT NULL AND plenty_variation_id > 0)',
                'with_item_only' => 'SUM(plenty_item_id > 0 AND (plenty_variation_id IS NULL OR plenty_variation_id = 0))',
            ])
        ) ?: [];

        return [
            'mapping_columns_present' => 1,
            'total' => (int) ($row['total'] ?? 0),
            'mapped' => (int) ($row['mapped'] ?? 0),
            'unmapped' => (int) ($row['total'] ?? 0) - (int) ($row['mapped'] ?? 0),
            'item_without_variation' => (int) ($row['with_item_only'] ?? 0),
        ];
    }
}
