<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Explain\Resolver;

use Byte8\PlentyHorizon\Api\ExplainServiceInterface;
use Byte8\PlentyHorizon\Model\Explain\AbstractResolver;

/**
 * Everything the connector knows about one SKU: the Magento product and its
 * PlentyONE mapping, the mirrored variations and items with their import
 * messages, export queue and stock rows, and every recent run, notification
 * and API error that mentions it.
 */
class Sku extends AbstractResolver
{
    public function getKind(): string
    {
        return ExplainServiceInterface::KIND_SKU;
    }

    public function resolve(string $id, array $snapshot): array
    {
        $connection = $this->getConnection();
        $evidence = [];

        $productTable = $this->table('catalog_product_entity');
        $productColumns = $this->existingColumns('catalog_product_entity', [
            'entity_id', 'sku', 'type_id', 'attribute_set_id', 'plenty_item_id', 'plenty_variation_id', 'created_at', 'updated_at',
        ]);
        $product = $connection->fetchRow(
            $connection->select()->from($productTable, $productColumns)->where('sku = ?', $id)
        ) ?: null;
        $evidence['product'] = $product;

        $variationIds = [];
        if ($this->tableExists('plenty_variation_entity')) {
            $select = $connection->select()
                ->from($this->table('plenty_variation_entity'), $this->existingColumns('plenty_variation_entity', [
                    'entity_id', 'parent_id', 'main_variation_id', 'number', 'sku', 'external_id', 'is_main', 'is_active', 'status',
                    'properties_inherited', 'categories_inherited', 'sales_prices_inherited', 'position', 'updated_at', 'collected_at',
                ]))
                ->where('number = ? OR sku = ?', $id);
            if (!empty($product['plenty_variation_id'])) {
                $select->orWhere('entity_id = ?', (int) $product['plenty_variation_id']);
            }
            $variations = $connection->fetchAll($select);
            $variationIds = array_map(static fn (array $v) => (int) $v['entity_id'], $variations);
            $evidence['variations'] = $variations;
        }

        if ($this->tableExists('plenty_item_entity')) {
            $select = $connection->select()
                ->from($this->table('plenty_item_entity'), ['entity_id', 'variation_id', 'product_id', 'status', 'item_type', 'processed_at', 'updated_at', 'collected_at', 'message']);
            $conditions = [];
            if ($variationIds) {
                $conditions[] = $connection->quoteInto('variation_id IN (?)', $variationIds);
            }
            if (!empty($product['plenty_item_id'])) {
                $conditions[] = $connection->quoteInto('entity_id = ?', (int) $product['plenty_item_id']);
            }
            if (!empty($product['entity_id'])) {
                $conditions[] = $connection->quoteInto('product_id = ?', (int) $product['entity_id']);
            }
            $items = $conditions ? $connection->fetchAll($select->where(implode(' OR ', $conditions))) : [];
            foreach ($items as &$item) {
                $item['messages'] = $this->summariseMessages($this->decodeMessages($item['message']), $this->config->getErrorLimit());
                unset($item['message']);
            }
            unset($item);
            $evidence['items'] = $items;
        }

        if ($product && $this->tableExists('plenty_item_export_queue')) {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('plenty_item_export_queue'))
                    ->where('entity_id = ?', (int) $product['entity_id'])
            );
            foreach ($rows as &$row) {
                $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message'] ?? null), 10);
                unset($row['message']);
            }
            unset($row);
            $evidence['item_export_queue'] = ['lookup' => 'entity_id = product entity_id', 'rows' => $rows];
        }

        if ($this->tableExists('plenty_stock_entity')) {
            $select = $connection->select()
                ->from($this->table('plenty_stock_entity'), ['entity_id', 'variation_id', 'product_id', 'sku', 'number', 'warehouse_id', 'status', 'stock_physical', 'reserved_stock', 'stock_net', 'processed_at', 'updated_at', 'collected_at', 'message'])
                ->where('sku = ? OR number = ?', $id);
            if ($variationIds) {
                $select->orWhere('variation_id IN (?)', $variationIds);
            }
            $stock = $connection->fetchAll($select);
            foreach ($stock as &$row) {
                $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message']), 5);
                unset($row['message']);
            }
            unset($row);
            $evidence['stock'] = $stock;
        }

        if ($this->tableExists('plenty_stock_export_queue')) {
            $evidence['stock_export_queue'] = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('plenty_stock_export_queue'), ['entity_id', 'sku', 'variation_id', 'status', 'trigger_reason', 'attempts', 'next_attempt_at', 'processed_at', 'last_pushed_qty', 'message', 'updated_at'])
                    ->where('sku = ?', $id)
                    ->order('entity_id DESC')
                    ->limit(10)
            );
        }

        $evidence['history_mentions'] = $this->historyMentions($id);
        $evidence['notifications'] = $this->notificationsFor(array_filter([$id, $product['entity_id'] ?? null]));
        $evidence['api_errors'] = $this->snapshotApiErrors($snapshot, $id);
        $evidence['integrity'] = $this->integrityRows($snapshot, array_filter([
            $id,
            $product['entity_id'] ?? null,
            $product['plenty_variation_id'] ?? null,
            ...$variationIds,
        ]));

        $problems = array_merge(
            $this->problemsOf($evidence['items'] ?? []),
            $this->problemsOf($evidence['stock'] ?? []),
            ...array_map(static fn (array $row) => $row['messages'], $evidence['history_mentions'])
        );
        $terms = $this->termsFrom($problems);
        foreach ($evidence['api_errors'] as $entry) {
            $terms = array_merge($terms, $this->termsFrom([['message' => $entry['message'], 'status' => 'error', 'metadata' => [], 'timestamp' => null]], 6));
        }

        return ['evidence' => $evidence, 'terms' => array_values(array_unique($terms))];
    }

    /**
     * Integrity sample rows of the latest snapshot that reference any of the ids.
     *
     * @param array<string, mixed> $snapshot
     * @param array<int, int|string> $ids
     * @return array<string, array<int, mixed>>
     */
    private function integrityRows(array $snapshot, array $ids): array
    {
        $ids = array_map('strval', $ids);
        $result = [];
        foreach ($snapshot['sections']['integrity']['item']['samples'] ?? [] as $key => $rows) {
            foreach ($rows as $row) {
                $values = array_map('strval', array_filter(is_array($row) ? $row : [$row], 'is_scalar'));
                if (array_intersect($values, $ids)) {
                    $result[$key][] = $row;
                }
            }
        }

        return $result;
    }
}
