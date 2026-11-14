<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api\Snapshot;

/**
 * One section of the diagnostic snapshot (profiles, cron, API errors, ...).
 *
 * Sections are registered on {@see \Byte8\PlentyHorizon\Model\SnapshotManagement}
 * via di.xml. `collect()` runs when a snapshot is built; `filter()` narrows a
 * stored section to the focus filters without touching the database.
 */
interface SectionInterface
{
    public function getCode(): string;

    /**
     * Build the section. Must not throw for ordinary data problems: report
     * them inside the returned array instead so one bad table does not lose
     * the whole snapshot.
     *
     * @return array<string, mixed>
     */
    public function collect(FiltersInterface $filters): array;

    /**
     * Narrow a previously collected section to the given filters.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function filter(array $data, FiltersInterface $filters): array;
}
