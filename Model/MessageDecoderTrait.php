<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model;

use Byte8\Core\Model\Source\StatusInterface;

/**
 * Shared helpers for the JSON the connector's message collector writes into
 * `byte8_profile_history.message`, `plenty_*_entity.message` and the queue
 * tables. Shapes seen in the wild:
 *   - `[[{message,status,metadata,timestamp}, ...], ...]` (history, one list per batch)
 *   - `{"messages": [...], "statistics": {...}, "request": {...}}` (entity tables)
 *   - `[{message,...}, ...]` (queues)
 */
trait MessageDecoderTrait
{
    /** @var string[] */
    protected const PROBLEM_STATUSES = [
        StatusInterface::ERROR,
        StatusInterface::FAILED,
        StatusInterface::CRITICAL,
        StatusInterface::WARNING,
        StatusInterface::MISSED,
    ];

    /**
     * Flatten any of the shapes above into a list of
     * `{message, status, metadata, timestamp}`.
     *
     * @return array<int, array{message: string, status: string, metadata: array, timestamp: mixed}>
     */
    protected function decodeMessages(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [[
                'message' => mb_substr(trim($json), 0, 500),
                'status' => StatusInterface::UNKNOWN,
                'metadata' => [],
                'timestamp' => null,
            ]];
        }

        if (isset($decoded['messages']) && is_array($decoded['messages'])) {
            $decoded = $decoded['messages'];
        }

        $result = [];
        $walk = function ($node) use (&$walk, &$result): void {
            if (!is_array($node)) {
                return;
            }

            if (array_key_exists('message', $node) && !is_array($node['message'])) {
                $result[] = [
                    'message' => (string) $node['message'],
                    'status' => (string) ($node['status'] ?? StatusInterface::UNKNOWN),
                    'metadata' => is_array($node['metadata'] ?? null) ? $node['metadata'] : [],
                    'timestamp' => $node['timestamp'] ?? null,
                ];
                return;
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($decoded);

        return $result;
    }

    /**
     * Counts per status plus the first `$limit` problem messages.
     *
     * @param array<int, array{message: string, status: string, metadata: array, timestamp: mixed}> $messages
     * @return array{total: int, counts: array<string, int>, problems: array<int, array<string, mixed>>}
     */
    protected function summariseMessages(array $messages, int $limit): array
    {
        $counts = [];
        $problems = [];
        foreach ($messages as $message) {
            $status = $message['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if (count($problems) < $limit && in_array($status, self::PROBLEM_STATUSES, true)) {
                $problems[] = $message;
            }
        }

        return ['total' => count($messages), 'counts' => $counts, 'problems' => $problems];
    }

    /**
     * Whether any message mentions `$needle` in its text or metadata.
     *
     * @param array<int, array{message: string, status: string, metadata: array, timestamp: mixed}> $messages
     * @return array<int, array<string, mixed>> The matching messages
     */
    protected function messagesMentioning(array $messages, string $needle, int $limit): array
    {
        $needle = mb_strtolower($needle);
        $result = [];
        foreach ($messages as $message) {
            $haystack = mb_strtolower($message['message'] . ' ' . json_encode($message['metadata']));
            if (str_contains($haystack, $needle)) {
                $result[] = $message;
                if (count($result) >= $limit) {
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * A grouping key for a message: digits, SKU-like tokens and quoted values
     * collapsed so repeated errors for different entities count as one kind.
     */
    protected function normaliseMessage(string $message): string
    {
        $key = preg_replace('/"[^"]*"/', '"…"', $message) ?? $message;
        $key = preg_replace('/\b[A-Z0-9][A-Z0-9_.-]{3,}\b/', '#', $key) ?? $key;
        $key = preg_replace('/\d+/', '#', $key) ?? $key;
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;

        return mb_substr(trim($key), 0, 160);
    }

    /**
     * Top repeated problem messages across many rows.
     *
     * @param array<int, array{message: string, status: string, metadata: array, timestamp: mixed}> $messages
     * @return array<int, array{key: string, count: int, statuses: string[], example: string}>
     */
    protected function groupProblems(array $messages, int $limit): array
    {
        $groups = [];
        foreach ($messages as $message) {
            if (!in_array($message['status'], self::PROBLEM_STATUSES, true)) {
                continue;
            }

            $key = $this->normaliseMessage($message['message']);
            if (!isset($groups[$key])) {
                $groups[$key] = ['key' => $key, 'count' => 0, 'statuses' => [], 'example' => mb_substr($message['message'], 0, 500)];
            }
            $groups[$key]['count']++;
            if (!in_array($message['status'], $groups[$key]['statuses'], true)) {
                $groups[$key]['statuses'][] = $message['status'];
            }
        }

        usort($groups, static fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return array_slice(array_values($groups), 0, $limit);
    }
}
