<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api;

/**
 * The connector support knowledge, as searchable sections. Sections come from
 * the Markdown files in this module's `docs/knowledge` directory, one section
 * per `##` heading, so a caller only receives the parts relevant to a query.
 */
interface KnowledgeInterface
{
    /**
     * @return array<int, array{id: string, title: string, doc_title: string, module: ?string, tags: string[], score: int, body: string}>
     */
    public function search(string $query, int $limit = 5): array;

    /**
     * All sections without bodies: id, title, doc_title, module, tags.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSections(): array;

    /**
     * @return array{id: string, title: string, doc_title: string, module: ?string, tags: string[], body: string}|null
     */
    public function getSection(string $id): ?array;
}
