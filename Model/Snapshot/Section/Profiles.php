<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\Core\Model\Source\StatusInterface;
use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * Every sync profile with its schedule, its last run (status, age, message
 * counts, first problems) and any run still marked running.
 */
class Profiles extends AbstractSection
{
    private const RUNNING_STATUSES = [StatusInterface::RUNNING, StatusInterface::PROCESSING];

    public function getCode(): string
    {
        return 'profiles';
    }

    public function collect(FiltersInterface $filters): array
    {
        $connection = $this->getConnection();
        $historyTable = $this->table('byte8_profile_history');

        $latestHistory = $connection->select()
            ->from(['h2' => $historyTable], ['MAX(h2.entity_id)'])
            ->where('h2.parent_id = p.entity_id');

        $select = $connection->select()
            ->from(['p' => $this->table('byte8_profile_entity')], ['entity_id', 'type_id', 'name', 'updated_at'])
            ->joinLeft(
                ['h' => $historyTable],
                'h.entity_id = (' . $latestHistory . ')',
                ['history_id' => 'entity_id', 'last_status' => 'status', 'last_run_at' => 'created_at', 'last_message' => 'message']
            )
            ->order('p.entity_id');

        $schedules = [];
        if ($this->tableExists('byte8_profile_schedule')) {
            foreach ($connection->fetchAll($connection->select()->from($this->table('byte8_profile_schedule'))) as $row) {
                $schedules[(string) $row['type_id']] = [
                    'enabled' => (bool) $row['status'],
                    'cron_expression' => $row['cron_expression'],
                ];
            }
        }

        $running = [];
        $runningSelect = $connection->select()
            ->from($historyTable, ['parent_id', 'cnt' => 'COUNT(*)', 'oldest' => 'MIN(created_at)'])
            ->where('status IN (?)', self::RUNNING_STATUSES)
            ->group('parent_id');
        foreach ($connection->fetchAll($runningSelect) as $row) {
            $running[(int) $row['parent_id']] = [
                'count' => (int) $row['cnt'],
                'oldest_started_at' => $row['oldest'],
                'oldest_age_seconds' => $this->ageSeconds($row['oldest']),
            ];
        }

        $profiles = [];
        foreach ($connection->fetchAll($select) as $row) {
            $id = (int) $row['entity_id'];
            $summary = $this->summariseMessages($this->decodeMessages($row['last_message']), 5);
            $profiles[] = [
                'id' => $id,
                'type_id' => $row['type_id'],
                'name' => $row['name'],
                'schedule' => $schedules[(string) $row['type_id']] ?? null,
                'last_run' => $row['history_id'] === null ? null : [
                    'history_id' => (int) $row['history_id'],
                    'status' => $row['last_status'],
                    'at' => $row['last_run_at'],
                    'age_seconds' => $this->ageSeconds($row['last_run_at']),
                    'message_counts' => $summary['counts'],
                    'problems' => $summary['problems'],
                ],
                'running' => $running[$id] ?? null,
            ];
        }

        return ['profiles' => $profiles];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        $data['profiles'] = array_values(array_filter(
            $data['profiles'] ?? [],
            fn (array $row) => $filters->matchesProfile($row['id'] ?? null, $row['type_id'] ?? null)
        ));

        return $data;
    }
}
