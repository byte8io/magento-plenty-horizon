<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api\Snapshot;

/**
 * Focus filters for a snapshot or an explain request. All optional.
 */
interface FiltersInterface
{
    public function getSku(): ?string;

    public function getOrder(): ?string;

    /**
     * Profile entity id or profile type id (for example `plenty_item_import`).
     */
    public function getProfile(): ?string;

    public function getSince(): ?\DateTimeImmutable;

    /**
     * Section codes to include; empty means all.
     *
     * @return string[]
     */
    public function getSections(): array;

    public function isEmpty(): bool;

    /**
     * Whether a profile id or type id matches the profile filter. Always true
     * when no profile filter is set.
     */
    public function matchesProfile(int|string|null $profileId, ?string $typeId): bool;

    /**
     * Whether a timestamp (any strtotime-parsable string) is on or after the
     * `since` filter. Always true when no `since` filter is set.
     */
    public function isSince(?string $timestamp): bool;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
