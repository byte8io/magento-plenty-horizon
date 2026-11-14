<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model;

use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Model\ResourceModel\Snapshot as SnapshotResource;
use Magento\Framework\Model\AbstractModel;

/**
 * @inheritDoc
 */
class Snapshot extends AbstractModel implements SnapshotInterface
{
    protected function _construct(): void
    {
        $this->_init(SnapshotResource::class);
    }

    public function getEntityId(): ?int
    {
        $id = $this->getData(self::ENTITY_ID);
        return $id === null ? null : (int) $id;
    }

    public function getGeneratedAt(): ?string
    {
        return $this->getData(self::GENERATED_AT);
    }

    public function setGeneratedAt(string $generatedAt): static
    {
        return $this->setData(self::GENERATED_AT, $generatedAt);
    }

    public function getDurationMs(): int
    {
        return (int) $this->getData(self::DURATION_MS);
    }

    public function setDurationMs(int $durationMs): static
    {
        return $this->setData(self::DURATION_MS, $durationMs);
    }

    public function getStatus(): string
    {
        return (string) ($this->getData(self::STATUS) ?: self::STATUS_OK);
    }

    public function setStatus(string $status): static
    {
        return $this->setData(self::STATUS, $status);
    }

    public function getSource(): string
    {
        return (string) ($this->getData(self::SOURCE) ?: self::SOURCE_CLI);
    }

    public function setSource(string $source): static
    {
        return $this->setData(self::SOURCE, $source);
    }

    public function getSummary(): array
    {
        return $this->decode($this->getData(self::SUMMARY));
    }

    public function setSummary(array $summary): static
    {
        return $this->setData(self::SUMMARY, $this->encode($summary));
    }

    public function getPayload(): array
    {
        return $this->decode($this->getData(self::PAYLOAD));
    }

    public function setPayload(array $payload): static
    {
        return $this->setData(self::PAYLOAD, $this->encode($payload));
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function encode(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
