<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api\Explain;

/**
 * Collects the evidence for one kind of entity. Registered on
 * {@see \Byte8\PlentyHorizon\Model\Explain\ExplainService} via di.xml.
 */
interface ResolverInterface
{
    public function getKind(): string;

    /**
     * @param string $id SKU, order increment id or entity id, profile id or type id
     * @param array<string, mixed> $snapshot The latest stored bundle, or [] when none exists
     * @return array{evidence: array<string, mixed>, terms: string[]} `terms` feed the knowledge search
     */
    public function resolve(string $id, array $snapshot): array;
}
