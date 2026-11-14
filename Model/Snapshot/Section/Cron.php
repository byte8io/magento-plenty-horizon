<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * Cron health. "No cron = no sync" is the first cause to rule out, so this
 * section carries the global heartbeat, every connector job's recent outcome,
 * currently running jobs and their age, the last failures with their
 * messages, and the profile schedules (a schedule with status 0 never runs).
 */
class Cron extends AbstractSection
{
    private const JOB_PATTERN = "(job_code LIKE 'plenty_%' OR job_code LIKE 'byte8_%')";

    public function getCode(): string
    {
        return 'cron';
    }

    public function collect(FiltersInterface $filters): array
    {
        $connection = $this->getConnection();
        $table = $this->table('cron_schedule');
        $window = $this->windowStart($filters);

        $heartbeat = $connection->fetchOne(
            $connection->select()->from($table, ['MAX(finished_at)'])->where('status = ?', 'success')
        );

        $jobs = [];
        $countsSelect = $connection->select()
            ->from($table, ['job_code', 'status', 'cnt' => 'COUNT(*)'])
            ->where(self::JOB_PATTERN)
            ->where('scheduled_at >= ?', $window)
            ->group(['job_code', 'status']);
        foreach ($connection->fetchAll($countsSelect) as $row) {
            $jobs[$row['job_code']]['counts'][$row['status']] = (int) $row['cnt'];
        }

        $lastSuccessSelect = $connection->select()
            ->from($table, ['job_code', 'last' => 'MAX(finished_at)'])
            ->where(self::JOB_PATTERN)
            ->where('status = ?', 'success')
            ->group('job_code');
        foreach ($connection->fetchAll($lastSuccessSelect) as $row) {
            $jobs[$row['job_code']]['last_success_at'] = $row['last'];
            $jobs[$row['job_code']]['last_success_age_seconds'] = $this->ageSeconds($row['last']);
        }

        $runningSelect = $connection->select()
            ->from($table, ['job_code', 'executed_at'])
            ->where(self::JOB_PATTERN)
            ->where('status = ?', 'running');
        foreach ($connection->fetchAll($runningSelect) as $row) {
            $jobs[$row['job_code']]['running'][] = [
                'executed_at' => $row['executed_at'],
                'age_seconds' => $this->ageSeconds($row['executed_at']),
            ];
        }
        ksort($jobs);

        $failuresSelect = $connection->select()
            ->from($table, ['job_code', 'status', 'scheduled_at', 'executed_at', 'finished_at', 'messages'])
            ->where(self::JOB_PATTERN)
            ->where('status IN (?)', ['error', 'missed'])
            ->where('scheduled_at >= ?', $window)
            ->order('schedule_id DESC')
            ->limit($this->config->getErrorLimit());
        $failures = array_map(static function (array $row): array {
            $row['messages'] = $row['messages'] === null ? null : mb_substr((string) $row['messages'], 0, 1000);
            return $row;
        }, $connection->fetchAll($failuresSelect));

        $schedules = [];
        if ($this->tableExists('byte8_profile_schedule')) {
            $schedules = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('byte8_profile_schedule'), ['entity_id', 'type_id', 'name', 'status', 'cron_expression', 'updated_at'])
                    ->order('type_id')
            );
            foreach ($schedules as &$schedule) {
                $schedule['status'] = (bool) $schedule['status'];
            }
            unset($schedule);
        }

        return [
            'window_start' => $window,
            'heartbeat' => [
                'last_success_finished_at' => $heartbeat ?: null,
                'age_seconds' => $this->ageSeconds($heartbeat ?: null),
            ],
            'jobs' => $jobs,
            'recent_failures' => $failures,
            'profile_schedules' => $schedules,
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        if ($filters->getProfile() === null) {
            return $data;
        }

        $needle = strtolower($filters->getProfile());
        $data['jobs'] = array_filter(
            $data['jobs'] ?? [],
            static fn (string $code) => str_contains(strtolower($code), $needle),
            ARRAY_FILTER_USE_KEY
        );
        $data['recent_failures'] = array_values(array_filter(
            $data['recent_failures'] ?? [],
            static fn (array $row) => str_contains(strtolower((string) $row['job_code']), $needle)
        ));
        $data['profile_schedules'] = array_values(array_filter(
            $data['profile_schedules'] ?? [],
            fn (array $row) => $filters->matchesProfile($row['entity_id'] ?? null, $row['type_id'] ?? null)
        ));

        return $data;
    }
}
