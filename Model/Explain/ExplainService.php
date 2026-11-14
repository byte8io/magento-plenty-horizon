<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Explain;

use Byte8\PlentyHorizon\Api\Explain\ResolverInterface;
use Byte8\PlentyHorizon\Api\ExplainServiceInterface;
use Byte8\PlentyHorizon\Api\KnowledgeInterface;
use Byte8\PlentyHorizon\Api\RedactorInterface;
use Byte8\PlentyHorizon\Api\SnapshotManagementInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * @inheritDoc
 */
class ExplainService implements ExplainServiceInterface
{
    private const KNOWLEDGE_LIMIT = 5;

    /** @var array<string, ResolverInterface> */
    private array $resolvers = [];

    /**
     * @param ResolverInterface[] $resolvers Registered via di.xml
     */
    public function __construct(
        private readonly SnapshotManagementInterface $snapshotManagement,
        private readonly KnowledgeInterface $knowledge,
        private readonly RedactorInterface $redactor,
        array $resolvers = []
    ) {
        foreach ($resolvers as $resolver) {
            if (!$resolver instanceof ResolverInterface) {
                throw new LocalizedException(__('Explain resolvers must implement %1.', ResolverInterface::class));
            }
            $this->resolvers[$resolver->getKind()] = $resolver;
        }
    }

    /**
     * @inheritDoc
     */
    public function explain(string $kind, string $id): array
    {
        $kind = strtolower(trim($kind));
        $id = trim($id);
        if (!isset($this->resolvers[$kind])) {
            throw new LocalizedException(
                __('Unknown explain kind "%1". Known kinds: %2.', $kind, implode(', ', $this->getKinds()))
            );
        }
        if ($id === '') {
            throw new LocalizedException(__('An identifier is required.'));
        }

        $snapshot = $this->snapshotManagement->getLatest();
        $result = $this->resolvers[$kind]->resolve($id, $snapshot?->getPayload() ?? []);

        $terms = $result['terms'] ?? [];
        $knowledge = $terms ? $this->knowledge->search(implode(' ', $terms), self::KNOWLEDGE_LIMIT) : [];

        return $this->redactor->redact([
            'kind' => $kind,
            'id' => $id,
            'generated_at' => gmdate('c'),
            'snapshot_generated_at' => $snapshot?->getGeneratedAt(),
            'evidence' => $result['evidence'] ?? [],
            'knowledge_terms' => $terms,
            'knowledge' => $knowledge,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getKinds(): array
    {
        return array_keys($this->resolvers);
    }
}
