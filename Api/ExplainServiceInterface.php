<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * Evidence for one entity: everything the connector knows about a SKU, an
 * order or a profile, plus the knowledge sections that match its problems.
 */
interface ExplainServiceInterface
{
    public const KIND_SKU = 'sku';
    public const KIND_ORDER = 'order';
    public const KIND_PROFILE = 'profile';

    /**
     * @return array<string, mixed> Redacted: kind, id, evidence, knowledge
     * @throws LocalizedException for an unknown kind
     */
    public function explain(string $kind, string $id): array;

    /**
     * @return string[]
     */
    public function getKinds(): array;
}
