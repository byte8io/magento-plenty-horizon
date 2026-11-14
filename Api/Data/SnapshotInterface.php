<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api\Data;

/**
 * One stored diagnostic snapshot: a redacted JSON bundle of the connector's
 * state at a point in time, plus summary counts for quick triage.
 */
interface SnapshotInterface
{
    public const ENTITY_ID = 'entity_id';
    public const GENERATED_AT = 'generated_at';
    public const DURATION_MS = 'duration_ms';
    public const STATUS = 'status';
    public const SOURCE = 'source';
    public const SUMMARY = 'summary';
    public const PAYLOAD = 'payload';

    public const STATUS_OK = 'ok';
    public const STATUS_PARTIAL = 'partial';

    public const SOURCE_CRON = 'cron';
    public const SOURCE_CLI = 'cli';
    public const SOURCE_API = 'api';

    public function getEntityId(): ?int;

    public function getGeneratedAt(): ?string;

    public function setGeneratedAt(string $generatedAt): static;

    public function getDurationMs(): int;

    public function setDurationMs(int $durationMs): static;

    public function getStatus(): string;

    public function setStatus(string $status): static;

    public function getSource(): string;

    public function setSource(string $source): static;

    /**
     * @return array<string, mixed>
     */
    public function getSummary(): array;

    /**
     * @param array<string, mixed> $summary
     */
    public function setSummary(array $summary): static;

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array;

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): static;
}
