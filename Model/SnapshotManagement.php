<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model;

use Byte8\Core\Logger\LogProcessorInterface;
use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Api\RedactorInterface;
use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;
use Byte8\PlentyHorizon\Api\Snapshot\SectionInterface;
use Byte8\PlentyHorizon\Api\SnapshotManagementInterface;
use Byte8\PlentyHorizon\Model\ResourceModel\Snapshot as SnapshotResource;
use Byte8\PlentyHorizon\Model\ResourceModel\Snapshot\CollectionFactory;
use Byte8\PlentyHorizon\Model\Snapshot\FiltersFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Monolog\Logger;

/**
 * @inheritDoc
 */
class SnapshotManagement implements SnapshotManagementInterface
{
    use MessageDecoderTrait;

    public const SCHEMA_VERSION = 1;

    /** @var array<string, SectionInterface> */
    private array $sections = [];

    /**
     * @param SectionInterface[] $sections Registered via di.xml; the key is informational, `getCode()` wins
     */
    public function __construct(
        private readonly RedactorInterface $redactor,
        private readonly SnapshotFactory $snapshotFactory,
        private readonly SnapshotResource $snapshotResource,
        private readonly CollectionFactory $collectionFactory,
        private readonly FiltersFactory $filtersFactory,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly LogProcessorInterface $logger,
        array $sections = []
    ) {
        foreach ($sections as $section) {
            if (!$section instanceof SectionInterface) {
                throw new LocalizedException(__('Snapshot sections must implement %1.', SectionInterface::class));
            }
            $this->sections[$section->getCode()] = $section;
        }
    }

    /**
     * @inheritDoc
     */
    public function build(?FiltersInterface $filters = null): array
    {
        $filters ??= $this->filtersFactory->create();
        $start = microtime(true);
        $sections = [];
        $errors = [];

        foreach ($this->sections as $code => $section) {
            if ($filters->getSections() && !in_array($code, $filters->getSections(), true)) {
                continue;
            }

            $sectionStart = microtime(true);
            try {
                $data = $section->collect($filters);
            } catch (\Throwable $e) {
                $errors[$code] = $e->getMessage();
                $this->logger->execute(
                    sprintf('Snapshot section "%s" failed: %s', $code, $e->getMessage()),
                    ['section' => $code],
                    Logger::WARNING
                );
                continue;
            }
            $data['_duration_ms'] = (int) round((microtime(true) - $sectionStart) * 1000);
            $sections[$code] = $data;
        }

        $payload = [
            'schema' => self::SCHEMA_VERSION,
            'generated_at' => gmdate('c'),
            'base_url' => $this->getBaseUrl(),
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'filters' => $filters->toArray(),
            'sections' => $sections,
            'errors' => $errors,
        ];

        $payload = $this->redactor->redact($payload);

        return $filters->isEmpty() ? $payload : $this->applyFilters($payload, $filters);
    }

    /**
     * @inheritDoc
     */
    public function refresh(string $source = SnapshotInterface::SOURCE_CLI): SnapshotInterface
    {
        $payload = $this->build();

        /** @var Snapshot $snapshot */
        $snapshot = $this->snapshotFactory->create();
        $snapshot->setGeneratedAt(gmdate('Y-m-d H:i:s'))
            ->setDurationMs((int) $payload['duration_ms'])
            ->setStatus($payload['errors'] ? SnapshotInterface::STATUS_PARTIAL : SnapshotInterface::STATUS_OK)
            ->setSource($source)
            ->setSummary($this->summarise($payload))
            ->setPayload($payload);

        $this->snapshotResource->save($snapshot);
        $this->snapshotResource->prune($this->config->getRetention());

        return $snapshot;
    }

    /**
     * @inheritDoc
     */
    public function getLatest(): ?SnapshotInterface
    {
        $collection = $this->collectionFactory->create();
        $collection->setOrder(SnapshotInterface::ENTITY_ID, 'DESC')->setPageSize(1)->setCurPage(1);

        /** @var SnapshotInterface|false $snapshot */
        $snapshot = $collection->getFirstItem();

        return $snapshot && $snapshot->getEntityId() ? $snapshot : null;
    }

    /**
     * @inheritDoc
     */
    public function applyFilters(array $payload, FiltersInterface $filters): array
    {
        foreach ($payload['sections'] ?? [] as $code => $data) {
            if ($filters->getSections() && !in_array($code, $filters->getSections(), true)) {
                unset($payload['sections'][$code]);
                continue;
            }
            if (isset($this->sections[$code]) && is_array($data)) {
                $payload['sections'][$code] = $this->sections[$code]->filter($data, $filters);
            }
        }
        $payload['filters'] = $filters->toArray();

        return $payload;
    }

    /**
     * Counts for quick triage, stored next to the bundle.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function summarise(array $payload): array
    {
        $s = $payload['sections'] ?? [];

        $profiles = $s['profiles']['profiles'] ?? [];
        $lastRunProblems = 0;
        $running = 0;
        foreach ($profiles as $profile) {
            if (in_array($profile['last_run']['status'] ?? '', self::PROBLEM_STATUSES, true)) {
                $lastRunProblems++;
            }
            $running += (int) ($profile['running']['count'] ?? 0);
        }

        $historyProblems = 0;
        foreach ($s['history']['rows'] ?? [] as $row) {
            foreach (self::PROBLEM_STATUSES as $status) {
                $historyProblems += (int) ($row['messages']['counts'][$status] ?? 0);
            }
        }

        $queueProblems = 0;
        foreach ($s['queues'] ?? [] as $queue) {
            if (is_array($queue)) {
                $queueProblems += (int) ($queue['problem_count'] ?? 0);
                foreach ($queue['counts'] ?? [] as $byStatus) {
                    if (is_array($byStatus) && isset($byStatus['count'])) {
                        continue;
                    }
                    foreach (is_array($byStatus) ? $byStatus : [] as $status => $info) {
                        if (in_array((string) $status, self::PROBLEM_STATUSES, true)) {
                            $queueProblems += (int) ($info['count'] ?? 0);
                        }
                    }
                }
            }
        }

        $entityProblems = 0;
        foreach ($s['entities']['tables'] ?? [] as $table) {
            $entityProblems += (int) ($table['problem_count'] ?? 0);
        }

        return [
            'generated_at' => $payload['generated_at'] ?? null,
            'duration_ms' => $payload['duration_ms'] ?? null,
            'profiles' => count($profiles),
            'profiles_last_run_failed' => $lastRunProblems,
            'profiles_running' => $running,
            'history_rows' => count($s['history']['rows'] ?? []),
            'history_problem_messages' => $historyProblems,
            'notifications' => (int) ($s['notifications']['total'] ?? 0),
            'api_errors' => (int) ($s['api_errors']['total_in_window'] ?? 0),
            'queue_problems' => $queueProblems,
            'entity_problems' => $entityProblems,
            'integrity_issues' => (int) ($s['integrity']['item']['total'] ?? 0) + (int) ($s['integrity']['order']['total'] ?? 0),
            'cron_heartbeat_age_seconds' => $s['cron']['heartbeat']['age_seconds'] ?? null,
            'pulsar_status' => $s['pulsar']['status'] ?? null,
            'section_errors' => array_keys($payload['errors'] ?? []),
        ];
    }

    private function getBaseUrl(): ?string
    {
        try {
            return $this->storeManager->getStore()->getBaseUrl();
        } catch (\Throwable) {
            return null;
        }
    }
}
