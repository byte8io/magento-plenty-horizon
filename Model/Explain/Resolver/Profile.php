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
 * One sync profile by entity id or type id: its configuration (values
 * redacted downstream, long values truncated), schedule, last runs with
 * problems, queue state and the cron rows that drive it.
 */
class Profile extends AbstractResolver
{
    private const RUNS = 10;
    private const VALUE_LENGTH = 500;

    public function getKind(): string
    {
        return ExplainServiceInterface::KIND_PROFILE;
    }

    public function resolve(string $id, array $snapshot): array
    {
        $connection = $this->getConnection();
        $evidence = [];

        $profileTable = $this->table('byte8_profile_entity');
        $select = $connection->select()->from($profileTable);
        $select->where(ctype_digit($id) ? 'entity_id = ?' : 'type_id = ?', ctype_digit($id) ? (int) $id : $id);
        $profile = $connection->fetchRow($select) ?: null;
        $evidence['profile'] = $profile;

        if ($profile === null) {
            return ['evidence' => $evidence, 'terms' => []];
        }

        $profileId = (int) $profile['entity_id'];
        $typeId = (string) $profile['type_id'];

        if ($this->tableExists('byte8_profile_schedule')) {
            $schedule = $connection->fetchRow(
                $connection->select()->from($this->table('byte8_profile_schedule'))->where('type_id = ?', $typeId)
            ) ?: null;
            if ($schedule) {
                $schedule['status'] = (bool) $schedule['status'];
            }
            $evidence['schedule'] = $schedule;
        }

        if ($this->tableExists('byte8_profile_config')) {
            $config = [];
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('byte8_profile_config'), ['scope', 'scope_id', 'path', 'value'])
                    ->where('parent_id = ?', $profileId)
                    ->order('path')
            );
            foreach ($rows as $row) {
                $value = (string) $row['value'];
                $decoded = json_decode($value, true);
                if (is_array($decoded) && mb_strlen($value) <= self::VALUE_LENGTH * 4) {
                    $value = $decoded;
                } elseif (mb_strlen($value) > self::VALUE_LENGTH) {
                    $value = mb_substr($value, 0, self::VALUE_LENGTH) . '… [truncated ' . mb_strlen($value) . ' chars]';
                }
                $key = $row['scope'] === 'default' ? $row['path'] : sprintf('%s [%s:%s]', $row['path'], $row['scope'], $row['scope_id']);
                $config[$key] = $value;
            }
            $evidence['config'] = $config;
        }

        $runs = [];
        $allProblems = [];
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->table('byte8_profile_history'), ['entity_id', 'status', 'created_at', 'updated_at', 'message'])
                ->where('parent_id = ?', $profileId)
                ->order('entity_id DESC')
                ->limit(self::RUNS)
        );
        foreach ($rows as $row) {
            $messages = $this->decodeMessages($row['message']);
            $summary = $this->summariseMessages($messages, $this->config->getErrorLimit());
            foreach ($summary['problems'] as $problem) {
                $allProblems[] = $problem;
            }
            $runs[] = [
                'history_id' => (int) $row['entity_id'],
                'status' => $row['status'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'messages' => $summary,
            ];
        }
        $evidence['runs'] = $runs;
        $evidence['problem_summary'] = $this->groupProblems($allProblems, 15);

        if ($this->tableExists('byte8_profile_queue')) {
            $counts = [];
            $queueRows = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('byte8_profile_queue'), ['subject_type_id', 'status', 'cnt' => 'COUNT(*)'])
                    ->where('subject_type_id LIKE ?', '%' . $this->escapeLike(str_replace(['plenty_', '_import', '_export'], '', $typeId)) . '%')
                    ->group(['subject_type_id', 'status'])
            );
            foreach ($queueRows as $row) {
                $counts[$row['subject_type_id']][$row['status']] = (int) $row['cnt'];
            }
            $evidence['queue_counts'] = $counts;
        }

        $evidence['cron'] = $connection->fetchAll(
            $connection->select()
                ->from($this->table('cron_schedule'), ['job_code', 'status', 'scheduled_at', 'executed_at', 'finished_at', 'messages'])
                ->where('job_code = ?', $typeId)
                ->order('schedule_id DESC')
                ->limit(10)
        );

        $evidence['notifications'] = $this->notificationsFor([]);
        if ($this->tableExists('byte8_profile_notification')) {
            $evidence['notifications'] = $connection->fetchAll(
                $connection->select()
                    ->from($this->table('byte8_profile_notification'), ['notification_id', 'entity_id', 'entity_type', 'severity', 'type', 'title', 'message', 'source', 'exception_class', 'created_at'])
                    ->where('profile_id = ?', $profileId)
                    ->order('notification_id DESC')
                    ->limit(20)
            );
        }

        return ['evidence' => $evidence, 'terms' => $this->termsFrom($allProblems)];
    }
}
