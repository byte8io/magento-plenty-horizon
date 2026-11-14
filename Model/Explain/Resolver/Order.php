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
 * One order by increment id or entity id: its Magento state, the mirrored
 * PlentyONE order rows with export messages, profile queue entries, and the
 * runs, notifications and API errors that mention it. Customer and address
 * data are not read.
 */
class Order extends AbstractResolver
{
    public function getKind(): string
    {
        return ExplainServiceInterface::KIND_ORDER;
    }

    public function resolve(string $id, array $snapshot): array
    {
        $connection = $this->getConnection();
        $evidence = [];

        $orderTable = $this->table('sales_order');
        $columns = ['entity_id', 'increment_id', 'state', 'status', 'store_id', 'created_at', 'updated_at', 'grand_total', 'total_paid', 'total_qty_ordered', 'is_virtual', 'coupon_code'];
        $select = $connection->select()->from($orderTable, $columns)->where('increment_id = ?', $id);
        $order = $connection->fetchRow($select) ?: null;
        if (!$order && ctype_digit($id)) {
            $order = $connection->fetchRow(
                $connection->select()->from($orderTable, $columns)->where('entity_id = ?', (int) $id)
            ) ?: null;
        }
        $evidence['order'] = $order;

        $incrementId = $order['increment_id'] ?? $id;
        $orderId = isset($order['entity_id']) ? (int) $order['entity_id'] : null;

        if ($this->tableExists('plenty_order_entity')) {
            $select = $connection->select()
                ->from($this->table('plenty_order_entity'), $this->existingColumns('plenty_order_entity', [
                    'entity_id', 'order_id', 'increment_id', 'status', 'type_id', 'status_id', 'status_name', 'status_lock', 'plenty_id',
                    'owner_id', 'referrer_id', 'location_id', 'external_order_id', 'created_at', 'updated_at',
                    'created_at_externally', 'updated_at_externally', 'collected_at', 'message',
                ]))
                ->where('increment_id = ?', $incrementId);
            if ($orderId !== null) {
                $select->orWhere('order_id = ?', $orderId);
            }
            $rows = $connection->fetchAll($select);
            foreach ($rows as &$row) {
                $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message'] ?? null), $this->config->getErrorLimit());
                unset($row['message']);
            }
            unset($row);
            $evidence['plenty_order'] = $rows;
        }

        if ($this->tableExists('byte8_profile_queue')) {
            $needles = array_values(array_unique(array_filter([$incrementId, $orderId], static fn ($v) => $v !== null && $v !== '')));
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('byte8_profile_queue'), ['entity_id', 'subject_entity_id', 'subject_type_id', 'status', 'metadata', 'message', 'updated_at'])
                    ->where('subject_entity_id IN (?)', array_map('strval', $needles))
                    ->order('entity_id DESC')
                    ->limit(20)
            );
            foreach ($rows as &$row) {
                $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message']), 10);
                $metadata = json_decode((string) $row['metadata'], true);
                $row['metadata'] = is_array($metadata) ? $metadata : $row['metadata'];
                unset($row['message']);
            }
            unset($row);
            $evidence['profile_queue'] = $rows;
        }

        $evidence['history_mentions'] = $this->historyMentions((string) $incrementId);
        $evidence['notifications'] = $this->notificationsFor(array_filter([$incrementId, $orderId]));
        $evidence['api_errors'] = $this->snapshotApiErrors($snapshot, (string) $incrementId);

        $integrity = [];
        foreach ($snapshot['sections']['integrity']['order']['samples'] ?? [] as $key => $rows) {
            foreach ($rows as $rowKey => $row) {
                $haystack = $rowKey . ' ' . json_encode($row);
                if (str_contains($haystack, (string) $incrementId) || ($orderId !== null && str_contains($haystack, (string) $orderId))) {
                    $integrity[$key][$rowKey] = $row;
                }
            }
        }
        $evidence['integrity'] = $integrity;

        $problems = array_merge(
            $this->problemsOf($evidence['plenty_order'] ?? []),
            $this->problemsOf($evidence['profile_queue'] ?? []),
            ...array_map(static fn (array $row) => $row['messages'], $evidence['history_mentions'])
        );

        return ['evidence' => $evidence, 'terms' => $this->termsFrom($problems)];
    }
}
