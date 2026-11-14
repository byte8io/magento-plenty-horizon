<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Api\Snapshot\SectionInterface;
use Byte8\PlentyHorizon\Model\Config;
use Byte8\PlentyHorizon\Model\MessageDecoderTrait;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Shared plumbing for snapshot sections: DB access, the time window and
 * message decoding. Sections read tables directly: the snapshot is a
 * read-only aggregate across modules and the repositories would load full
 * models for thousands of rows.
 */
abstract class AbstractSection implements SectionInterface
{
    use MessageDecoderTrait;

    public function __construct(
        protected readonly ResourceConnection $resourceConnection,
        protected readonly Config $config
    ) {
    }

    /**
     * @inheritDoc
     */
    public function filter(array $data, FiltersInterface $filters): array
    {
        return $data;
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    protected function table(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }

    protected function tableExists(string $name): bool
    {
        try {
            return $this->getConnection()->isTableExists($this->table($name));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Start of the window the section reports on: the `since` filter, or the
     * configured history window ending now. UTC, MySQL format.
     */
    protected function windowStart(FiltersInterface $filters): string
    {
        $since = $filters->getSince()
            ?? new \DateTimeImmutable(sprintf('-%d hours', $this->config->getHistoryHours()), new \DateTimeZone('UTC'));

        return $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    protected function ageSeconds(?string $timestamp): ?int
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        $time = strtotime($timestamp);

        return $time === false ? null : max(0, time() - $time);
    }

    /**
     * `GROUP BY status` counts for a table, optionally restricted by a WHERE clause.
     *
     * @return array<string, int>
     */
    protected function countByStatus(string $table, string $statusColumn = 'status', ?string $where = null): array
    {
        $select = $this->getConnection()->select()
            ->from($this->table($table), [$statusColumn, 'cnt' => 'COUNT(*)'])
            ->group($statusColumn);
        if ($where !== null) {
            $select->where($where);
        }

        $result = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            $result[(string) ($row[$statusColumn] ?? '')] = (int) $row['cnt'];
        }

        return $result;
    }

    /**
     * @param string[] $statuses
     */
    protected function sumProblemStatuses(array $counts, array $statuses = self::PROBLEM_STATUSES): int
    {
        $sum = 0;
        foreach ($statuses as $status) {
            $sum += (int) ($counts[$status] ?? 0);
        }

        return $sum;
    }
}
