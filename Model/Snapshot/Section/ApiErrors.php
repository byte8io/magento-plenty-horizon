<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot\Section;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Model\Config;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;

/**
 * PlentyONE API failures from the tail of the connector log. The HTTP client
 * logs every failed request at ERROR with `uri` and `method` in the Monolog
 * context (and the request body when verbose mode is on; that is dropped
 * here, only its presence is recorded). Entries are grouped by message
 * pattern and endpoint so a storm of one error reads as one line.
 */
class ApiErrors extends AbstractSection
{
    private const TAIL_BYTES = 4 * 1024 * 1024;
    private const LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
    private const LINE_PATTERN = '/^\[(?<time>[^\]]+)\] (?<channel>[\w.-]+)\.(?<level>[A-Z]+): (?<rest>.*)$/s';

    public function __construct(
        ResourceConnection $resourceConnection,
        Config $config,
        private readonly DirectoryList $directoryList
    ) {
        parent::__construct($resourceConnection, $config);
    }

    public function getCode(): string
    {
        return 'api_errors';
    }

    public function collect(FiltersInterface $filters): array
    {
        $relative = ltrim($this->config->getLogFile(), '/');
        $path = $this->directoryList->getRoot() . '/' . $relative;
        $window = $this->windowStart($filters);
        $windowTime = strtotime($window . ' UTC') ?: 0;

        $result = [
            'file' => $relative,
            'exists' => false,
            'window_start' => $window,
            'total_in_window' => 0,
            'entries' => [],
            'groups' => [],
        ];

        if (!is_file($path) || !is_readable($path)) {
            return $result;
        }

        $size = (int) filesize($path);
        [$content, $read] = $this->tail($path, $size);
        $result['exists'] = true;
        $result['size_bytes'] = $size;
        $result['tail_bytes_read'] = $read;
        $result['truncated'] = $read < $size;

        $entries = [];
        $groups = [];
        foreach ($this->splitEntries($content) as $raw) {
            if (!preg_match(self::LINE_PATTERN, $raw, $m) || !in_array($m['level'], self::LEVELS, true)) {
                continue;
            }
            $time = strtotime($m['time']);
            if ($time === false || $time < $windowTime) {
                continue;
            }

            [$message, $context] = $this->splitTrailingJson(trim($m['rest']));
            $entry = [
                'time' => gmdate('c', $time),
                'level' => $m['level'],
                'message' => mb_substr($message, 0, 1000),
                'uri' => isset($context['uri']) ? $this->shortUri((string) $context['uri']) : null,
                'method' => $context['method'] ?? null,
                'http_status' => preg_match('/\b([45]\d\d)\b/', $message, $s) ? (int) $s[1] : null,
                'has_request_params' => isset($context['params']),
            ];
            foreach ($context as $key => $value) {
                if (!in_array($key, ['uri', 'method', 'params'], true) && is_scalar($value)) {
                    $entry['context'][$key] = is_string($value) ? mb_substr($value, 0, 300) : $value;
                }
            }
            $entries[] = $entry;

            $groupKey = $this->normaliseMessage($message) . '|' . ($entry['method'] ?? '') . ' ' . $this->uriPattern($entry['uri']);
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'count' => 0,
                    'message' => mb_substr($message, 0, 300),
                    'method' => $entry['method'],
                    'uri_pattern' => $this->uriPattern($entry['uri']),
                    'http_status' => $entry['http_status'],
                    'first_seen' => $entry['time'],
                    'last_seen' => $entry['time'],
                ];
            }
            $groups[$groupKey]['count']++;
            $groups[$groupKey]['last_seen'] = $entry['time'];
        }

        usort($groups, static fn (array $a, array $b) => $b['count'] <=> $a['count']);

        $result['total_in_window'] = count($entries);
        $result['entries'] = array_slice(array_reverse($entries), 0, $this->config->getApiErrorLimit());
        $result['groups'] = array_slice(array_values($groups), 0, 30);

        return $result;
    }

    public function filter(array $data, FiltersInterface $filters): array
    {
        $needle = $filters->getSku() ?? $filters->getOrder();
        if ($needle === null && $filters->getSince() === null) {
            return $data;
        }

        $data['entries'] = array_values(array_filter(
            $data['entries'] ?? [],
            static function (array $entry) use ($needle, $filters): bool {
                if (!$filters->isSince($entry['time'] ?? null)) {
                    return false;
                }
                return $needle === null
                    || stripos(($entry['message'] ?? '') . ' ' . json_encode($entry['context'] ?? []), $needle) !== false;
            }
        ));

        return $data;
    }

    /**
     * @return array{0: string, 1: int} Content read and the number of bytes
     */
    private function tail(string $path, int $size): array
    {
        $offset = max(0, $size - self::TAIL_BYTES);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ['', 0];
        }

        try {
            if ($offset > 0) {
                fseek($handle, $offset);
                fgets($handle); // drop the partial first line
            }
            $content = stream_get_contents($handle) ?: '';
        } finally {
            fclose($handle);
        }

        return [$content, strlen($content)];
    }

    /**
     * Monolog allows inline line breaks (stack traces), so an entry runs from
     * one `[timestamp] channel.LEVEL:` line to the next.
     *
     * @return string[]
     */
    private function splitEntries(string $content): array
    {
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            if (preg_match('/^\[\d{4}-\d{2}-\d{2}[T ]/', $line)) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = $line;
            } elseif ($current !== null) {
                $current .= "\n" . $line;
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * Split `message {"context":...} {"extra":...}` into the message and the
     * decoded context. Context and extra are omitted by the formatter when
     * empty, so neither may be present.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function splitTrailingJson(string $rest): array
    {
        $pos = strpos($rest, ' {"');
        if ($pos === false) {
            return [$rest, []];
        }

        $message = substr($rest, 0, $pos);
        $json = substr($rest, $pos + 1);

        $context = json_decode($json, true);
        if (is_array($context)) {
            return [$message, $context];
        }

        $split = strrpos($json, '} {');
        if ($split !== false) {
            $context = json_decode(substr($json, 0, $split + 1), true);
            if (is_array($context)) {
                return [$message, $context];
            }
        }

        return [$message, ['_unparsed_context' => mb_substr($json, 0, 300)]];
    }

    private function shortUri(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $query = parse_url($uri, PHP_URL_QUERY);

        return ($path ?: $uri) . ($query ? '?' . mb_substr($query, 0, 200) : '');
    }

    private function uriPattern(?string $uri): string
    {
        if ($uri === null) {
            return '';
        }
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: $uri);

        return preg_replace('/\d+/', '{id}', $path) ?? $path;
    }
}
