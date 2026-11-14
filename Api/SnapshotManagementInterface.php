<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api;

use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * Builds, stores and reads diagnostic snapshots.
 *
 * Every bundle that leaves this service has passed the {@see RedactorInterface}.
 */
interface SnapshotManagementInterface
{
    /**
     * Build a fresh bundle without storing it. Section filters are honoured at
     * collection time, focus filters (sku, order, profile, since) afterwards.
     *
     * @return array<string, mixed>
     */
    public function build(?FiltersInterface $filters = null): array;

    /**
     * Build the complete bundle, store it, prune old snapshots.
     */
    public function refresh(string $source = SnapshotInterface::SOURCE_CLI): SnapshotInterface;

    public function getLatest(): ?SnapshotInterface;

    /**
     * Narrow a stored bundle to the given filters.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyFilters(array $payload, FiltersInterface $filters): array;
}
