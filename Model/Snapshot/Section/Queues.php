<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * The connector's work queues: the generic profile queue and the item, stock
 * and category export queues. Counts by status, how old the oldest pending
 * entry is, retry exhaustion, and the latest failed entries with messages.
 */
class Queues extends AbstractSection
{
    public function getCode(): string
    {
        return 'queues';
    }

    public function collect(FiltersInterface $filters): array
    {
        return [
            'profile_queue' => $this->profileQueue(),
            'item_export_queue' => $this->simpleQueue(
                'plenty_item_export_queue',
                ['entity_id', 'status', 'attempts', 'updated_at'],
                'updated_at'
            ),
            'stock_export_queue' => $this->simpleQueue(
                'plenty_stock_export_queue',
                ['entity_id', 'sku', 'variation_id', 'status', 'trigger_reason', 'attempts', 'next_attempt_at', 'processed_at', 'updated_at'],
                'updated_at'
            ),
            'category_export_queue' => $this->simpleQueue(
                'plenty_category_export_queue',
                ['entity_id', 'parent_id', 'status', 'updated_at'],
                'updated_at'
            ),
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        if ($filters->getProfile() !== null) {
            $needle = strtolower($filters->getProfile());
            $queue = $data['profile_queue'] ?? [];
            $queue['counts'] = array_filter(
                $queue['counts'] ?? [],
                static fn (string $type) => str_contains(strtolower($type), $needle),
                ARRAY_FILTER_USE_KEY
            );
            $queue['problems'] = array_values(array_filter(
                $queue['problems'] ?? [],
                static fn (array $row) => str_contains(strtolower((string) ($row['subject_type_id'] ?? '')), $needle)
            ));
            $data['profile_queue'] = $queue;
        }

        if ($filters->getSku() !== null && isset($data['stock_export_queue']['problems'])) {
            $sku = $filters->getSku();
            $data['stock_export_queue']['problems'] = array_values(array_filter(
                $data['stock_export_queue']['problems'],
                static fn (array $row) => strcasecmp((string) ($row['sku'] ?? ''), $sku) === 0
            ));
        }

        if ($filters->getOrder() !== null && isset($data['profile_queue']['problems'])) {
            $order = $filters->getOrder();
            $data['profile_queue']['problems'] = array_values(array_filter(
                $data['profile_queue']['problems'],
                static fn (array $row) => (string) ($row['subject_entity_id'] ?? '') === $order
            ));
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function profileQueue(): array
    {
        $tableName = 'byte8_profile_queue';
        if (!$this->tableExists($tableName)) {
            return ['installed' => false];
        }

        $connection = $this->getConnection();
        $table = $this->table($tableName);

        $counts = [];
        $select = $connection->select()
            ->from($table, ['subject_type_id', 'status', 'cnt' => 'COUNT(*)', 'oldest' => 'MIN(updated_at)'])
            ->group(['subject_type_id', 'status']);
        foreach ($connection->fetchAll($select) as $row) {
            $counts[(string) $row['subject_type_id']][(string) $row['status']] = [
                'count' => (int) $row['cnt'],
                'oldest_updated_at' => $row['oldest'],
                'oldest_age_seconds' => $this->ageSeconds($row['oldest']),
            ];
        }

        $problemSelect = $connection->select()
            ->from($table, ['entity_id', 'subject_entity_id', 'subject_type_id', 'status', 'message', 'updated_at'])
            ->where('status IN (?)', self::PROBLEM_STATUSES)
            ->order('entity_id DESC')
            ->limit($this->config->getErrorLimit());

        return [
            'installed' => true,
            'counts' => $counts,
            'problems' => $this->withMessageSummary($connection->fetchAll($problemSelect)),
        ];
    }

    /**
     * @param string[] $columns
     * @return array<string, mixed>
     */
    private function simpleQueue(string $tableName, array $columns, string $orderBy): array
    {
        if (!$this->tableExists($tableName)) {
            return ['installed' => false];
        }

        $connection = $this->getConnection();
        $table = $this->table($tableName);
        $counts = $this->countByStatus($tableName);

        $result = [
            'installed' => true,
            'counts' => $counts,
            'problem_count' => $this->sumProblemStatuses($counts),
        ];

        $describe = $connection->describeTable($table);
        if (isset($describe['attempts'])) {
            $result['retry_exhausted'] = (int) $connection->fetchOne(
                $connection->select()->from($table, ['COUNT(*)'])->where('attempts >= 3')
            );
        }

        $pendingStatuses = ['pending', 'pending_collect', 'deferred', 'new'];
        $result['oldest_pending_at'] = $connection->fetchOne(
            $connection->select()->from($table, ['MIN(' . $orderBy . ')'])->where('status IN (?)', $pendingStatuses)
        ) ?: null;
        $result['oldest_pending_age_seconds'] = $this->ageSeconds($result['oldest_pending_at']);

        $columns = array_values(array_filter($columns, static fn (string $c) => isset($describe[$c])));
        $problemSelect = $connection->select()
            ->from($table, array_merge($columns, isset($describe['message']) ? ['message'] : []))
            ->where('status IN (?)', self::PROBLEM_STATUSES)
            ->order($orderBy . ' DESC')
            ->limit($this->config->getErrorLimit());
        $result['problems'] = $this->withMessageSummary($connection->fetchAll($problemSelect));

        return $result;
    }

    /**
     * Replace the raw `message` JSON of each row with a summary.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withMessageSummary(array $rows): array
    {
        foreach ($rows as &$row) {
            if (array_key_exists('message', $row)) {
                $row['messages'] = $this->summariseMessages($this->decodeMessages($row['message']), 5);
                unset($row['message']);
            }
        }
        unset($row);

        return $rows;
    }
}
