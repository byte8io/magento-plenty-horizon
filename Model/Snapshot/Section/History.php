<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * Recent profile runs with their message counts and first problems, and the
 * most repeated problem messages across all of them (digits and identifiers
 * collapsed so one root cause shows as one line with a count).
 */
class History extends AbstractSection
{
    public function getCode(): string
    {
        return 'history';
    }

    public function collect(FiltersInterface $filters): array
    {
        $connection = $this->getConnection();
        $window = $this->windowStart($filters);

        $select = $connection->select()
            ->from($this->table('byte8_profile_history'), ['entity_id', 'parent_id', 'type_id', 'status', 'created_at', 'updated_at', 'message'])
            ->where('created_at >= ?', $window)
            ->order('entity_id DESC')
            ->limit($this->config->getHistoryLimit());

        if ($filters->getProfile() !== null) {
            $select->where('parent_id = ? OR type_id = ?', $filters->getProfile());
        }

        $rows = [];
        $allMessages = [];
        foreach ($connection->fetchAll($select) as $row) {
            $messages = $this->decodeMessages($row['message']);
            $summary = $this->summariseMessages($messages, $this->config->getErrorLimit());
            foreach ($messages as $message) {
                $allMessages[] = $message;
            }
            $rows[] = [
                'id' => (int) $row['entity_id'],
                'profile_id' => (int) $row['parent_id'],
                'type_id' => $row['type_id'],
                'status' => $row['status'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'messages' => $summary,
            ];
        }

        return [
            'window_start' => $window,
            'rows' => $rows,
            'problem_summary' => $this->groupProblems($allMessages, 20),
        ];
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        if ($filters->getProfile() === null && $filters->getSince() === null) {
            return $data;
        }

        $rows = array_values(array_filter(
            $data['rows'] ?? [],
            fn (array $row) => $filters->matchesProfile($row['profile_id'] ?? null, $row['type_id'] ?? null)
                && $filters->isSince($row['created_at'] ?? null)
        ));

        $problems = [];
        foreach ($rows as $row) {
            foreach ($row['messages']['problems'] ?? [] as $problem) {
                $problems[] = $problem;
            }
        }

        $data['rows'] = $rows;
        $data['problem_summary'] = $this->groupProblems($problems, 20);
        $data['problem_summary_note'] = 'Rebuilt from the kept rows\' first problems only.';

        return $data;
    }
}
