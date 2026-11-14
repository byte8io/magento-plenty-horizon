<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Explain;

use Byte8\PlentyHorizon\Api\Explain\ResolverInterface;
use Byte8\PlentyHorizon\Model\Config;
use Byte8\PlentyHorizon\Model\MessageDecoderTrait;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Shared lookups for explain resolvers: history rows that mention an
 * identifier, notifications for it, and the API errors in the latest
 * snapshot that name it.
 */
abstract class AbstractResolver implements ResolverInterface
{
    use MessageDecoderTrait;

    private const HISTORY_DAYS = 30;

    public function __construct(
        protected readonly ResourceConnection $resourceConnection,
        protected readonly Config $config
    ) {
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
     * Columns of `$columns` that exist on `$table`.
     *
     * @param string[] $columns
     * @return string[]
     */
    protected function existingColumns(string $table, array $columns): array
    {
        $describe = $this->getConnection()->describeTable($this->table($table));

        return array_values(array_filter($columns, static fn (string $c) => isset($describe[$c])));
    }

    /**
     * Profile runs of the last 30 days whose messages mention `$needle`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function historyMentions(string $needle, int $limit = 30): array
    {
        $connection = $this->getConnection();
        $since = (new \DateTimeImmutable(sprintf('-%d days', self::HISTORY_DAYS), new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $select = $connection->select()
            ->from($this->table('byte8_profile_history'), ['entity_id', 'parent_id', 'type_id', 'status', 'created_at', 'message'])
            ->where('created_at >= ?', $since)
            ->where('message LIKE ?', '%' . $this->escapeLike($needle) . '%')
            ->order('entity_id DESC')
            ->limit($limit * 2);

        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $messages = $this->messagesMentioning($this->decodeMessages($row['message']), $needle, 10);
            if (!$messages) {
                continue;
            }
            $result[] = [
                'history_id' => (int) $row['entity_id'],
                'profile_id' => (int) $row['parent_id'],
                'type_id' => $row['type_id'],
                'status' => $row['status'],
                'created_at' => $row['created_at'],
                'messages' => $messages,
            ];
            if (count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param string[] $needles Entity ids or text to match
     * @return array<int, array<string, mixed>>
     */
    protected function notificationsFor(array $needles, int $limit = 20): array
    {
        $needles = array_values(array_filter(array_map('strval', $needles), static fn (string $n) => $n !== ''));
        if (!$needles || !$this->tableExists('byte8_profile_notification')) {
            return [];
        }

        $connection = $this->getConnection();
        $conditions = [$connection->quoteInto('entity_id IN (?)', $needles)];
        foreach ($needles as $needle) {
            $conditions[] = $connection->quoteInto('message LIKE ?', '%' . $this->escapeLike($needle) . '%');
        }

        $select = $connection->select()
            ->from($this->table('byte8_profile_notification'), [
                'notification_id', 'profile_id', 'entity_id', 'entity_type', 'severity', 'type', 'title', 'message',
                'source', 'exception_class', 'created_at',
            ])
            ->where(implode(' OR ', $conditions))
            ->order('notification_id DESC')
            ->limit($limit);

        return array_map(static function (array $row): array {
            $row['message'] = mb_substr((string) $row['message'], 0, 500);
            return $row;
        }, $connection->fetchAll($select));
    }

    /**
     * API error entries of the latest snapshot that mention `$needle`.
     *
     * @param array<string, mixed> $snapshot
     * @return array<int, array<string, mixed>>
     */
    protected function snapshotApiErrors(array $snapshot, string $needle, int $limit = 20): array
    {
        $entries = $snapshot['sections']['api_errors']['entries'] ?? [];
        $result = [];
        foreach ($entries as $entry) {
            $haystack = ($entry['message'] ?? '') . ' ' . ($entry['uri'] ?? '') . ' ' . json_encode($entry['context'] ?? []);
            if (stripos($haystack, $needle) !== false) {
                $result[] = $entry;
                if (count($result) >= $limit) {
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Search terms for the knowledge base from a set of problem messages:
     * words of four letters or more, identifiers and numbers dropped.
     *
     * @param array<int, array{message: string, status: string, metadata: array, timestamp: mixed}> $messages
     * @return string[]
     */
    protected function termsFrom(array $messages, int $limit = 16): array
    {
        $terms = [];
        foreach ($messages as $message) {
            if (!in_array($message['status'], self::PROBLEM_STATUSES, true)) {
                continue;
            }
            $text = preg_replace('/"[^"]*"|\[[^\]]*\]|\d+/', ' ', $message['message']) ?? '';
            foreach (preg_split('/[^\p{L}_]+/u', mb_strtolower($text)) ?: [] as $word) {
                if (mb_strlen($word) >= 4) {
                    $terms[$word] = true;
                }
            }
            if (count($terms) >= $limit) {
                break;
            }
        }

        return array_slice(array_keys($terms), 0, $limit);
    }

    /**
     * Collect every problem message from rows that carry a `messages` summary.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{message: string, status: string, metadata: array, timestamp: mixed}>
     */
    protected function problemsOf(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            foreach ($row['messages']['problems'] ?? ($row['messages'] ?? []) as $message) {
                if (is_array($message) && isset($message['message'])) {
                    $result[] = $message;
                }
            }
        }

        return $result;
    }

    protected function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
