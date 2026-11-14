<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Horizon;

use Byte8\Horizon\Api\Diagnostics\SourceInterface;
use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Api\ExplainServiceInterface;
use Byte8\PlentyHorizon\Api\KnowledgeInterface;
use Byte8\PlentyHorizon\Api\SnapshotManagementInterface;
use Byte8\PlentyHorizon\Model\Snapshot\Filters;
use Byte8\PlentyHorizon\Model\Snapshot\FiltersFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;

/**
 * The PlentyONE connector as a Horizon diagnostics source: serves the stored
 * snapshot, the explain evidence and the knowledge sections to the gateway's
 * `integration_*` tools. Everything returned has passed the module's
 * Redactor (snapshot and explain are redacted at build time).
 */
class DiagnosticsSource implements SourceInterface
{
    public const TYPE = 'plenty';

    public function __construct(
        private readonly SnapshotManagementInterface $snapshotManagement,
        private readonly ExplainServiceInterface $explainService,
        private readonly KnowledgeInterface $knowledge,
        private readonly FiltersFactory $filtersFactory,
        private readonly Manager $moduleManager
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getLabel(): string
    {
        return 'PlentyONE connector';
    }

    public function isAvailable(): bool
    {
        return $this->moduleManager->isEnabled('Byte8_PlentyCore');
    }

    /**
     * @inheritDoc
     */
    public function snapshot(array $filters): array
    {
        $since = isset($filters['since']) && $filters['since'] !== '' ? (string) $filters['since'] : null;
        if ($since !== null && Filters::parseSince($since) === null) {
            throw new \InvalidArgumentException(sprintf('Cannot parse since "%s". Use 2h, 7d or a date/time.', $since));
        }

        /** @var Filters $focus */
        $focus = $this->filtersFactory->create([
            'sku' => $filters['sku'] ?? null,
            'order' => $filters['order'] ?? null,
            'profile' => $filters['profile'] ?? null,
            'since' => $since,
            'sections' => array_values(array_filter(array_map('strval', (array) ($filters['sections'] ?? [])))),
        ]);

        $snapshot = !empty($filters['refresh'])
            ? $this->snapshotManagement->refresh(SnapshotInterface::SOURCE_API)
            : ($this->snapshotManagement->getLatest() ?? $this->snapshotManagement->refresh(SnapshotInterface::SOURCE_API));

        $payload = $snapshot->getPayload();
        if (!$focus->isEmpty()) {
            $payload = $this->snapshotManagement->applyFilters($payload, $focus);
        }

        $payload['snapshot'] = [
            'id' => $snapshot->getEntityId(),
            'generated_at' => $snapshot->getGeneratedAt(),
            'status' => $snapshot->getStatus(),
            'built_by' => $snapshot->getSource(),
            'summary' => $snapshot->getSummary(),
        ];

        return $payload;
    }

    /**
     * @inheritDoc
     */
    public function getExplainKinds(): array
    {
        return $this->explainService->getKinds();
    }

    /**
     * @inheritDoc
     */
    public function explain(string $kind, string $id): array
    {
        try {
            return $this->explainService->explain($kind, $id);
        } catch (LocalizedException $e) {
            throw new \InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @inheritDoc
     */
    public function searchKnowledge(string $query, int $limit): array
    {
        $results = [];
        foreach ($this->knowledge->search($query, $limit) as $section) {
            $results[] = array_intersect_key(
                $section,
                array_flip(['id', 'title', 'doc_title', 'module', 'tags', 'score', 'body'])
            );
        }

        return ['query' => $query, 'results' => $results];
    }
}
