<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * The Profile Notification Center: structured errors with exception class,
 * source and entity, which is where stack traces live. Stack traces
 * themselves are left out; the class and message identify the failure.
 */
class Notifications extends AbstractSection
{
    private const TABLE = 'byte8_profile_notification';

    public function getCode(): string
    {
        return 'notifications';
    }

    public function collect(FiltersInterface $filters): array
    {
        if (!$this->tableExists(self::TABLE)) {
            return ['installed' => false];
        }

        $connection = $this->getConnection();
        $table = $this->table(self::TABLE);
        $window = $this->windowStart($filters);

        $select = $connection->select()
            ->from($table, [
                'notification_id', 'profile_id', 'process_id', 'entity_id', 'entity_type', 'severity', 'type',
                'title', 'message', 'source', 'exception_class', 'created_at',
            ])
            ->where('created_at >= ?', $window)
            ->order('notification_id DESC')
            ->limit($this->config->getHistoryLimit());
        if ($filters->getProfile() !== null && ctype_digit($filters->getProfile())) {
            $select->where('profile_id = ?', (int) $filters->getProfile());
        }

        $rows = array_map(static function (array $row): array {
            $row['message'] = mb_substr((string) $row['message'], 0, 500);
            return $row;
        }, $connection->fetchAll($select));

        $total = (int) $connection->fetchOne(
            $connection->select()->from($table, ['COUNT(*)'])->where('created_at >= ?', $window)
        );

        return [
            'installed' => true,
            'window_start' => $window,
            'total' => $total,
            'by_severity' => $this->countByStatus(self::TABLE, 'severity', $connection->quoteInto('created_at >= ?', $window)),
            'by_type' => $this->countByStatus(self::TABLE, 'type', $connection->quoteInto('created_at >= ?', $window)),
            'rows' => $rows,
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        if (!($data['installed'] ?? false) || $filters->isEmpty()) {
            return $data;
        }

        $entity = $filters->getSku() ?? $filters->getOrder();
        $data['rows'] = array_values(array_filter(
            $data['rows'] ?? [],
            static function (array $row) use ($filters, $entity): bool {
                if (!$filters->isSince($row['created_at'] ?? null)) {
                    return false;
                }
                if ($filters->getProfile() !== null && !$filters->matchesProfile($row['profile_id'] ?? null, null)) {
                    return false;
                }
                if ($entity !== null) {
                    $haystack = strtolower(($row['entity_id'] ?? '') . ' ' . ($row['message'] ?? '') . ' ' . ($row['title'] ?? ''));
                    return str_contains($haystack, strtolower($entity));
                }
                return true;
            }
        ));

        return $data;
    }
}
