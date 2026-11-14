<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\Snapshot;

use Byte8\PlentyHorizon\Api\Snapshot\FiltersInterface;

/**
 * @inheritDoc
 */
class Filters implements FiltersInterface
{
    private ?string $sku;
    private ?string $order;
    private ?string $profile;
    private ?\DateTimeImmutable $since;
    /** @var string[] */
    private array $sections;

    /**
     * @param string[] $sections
     * @param \DateTimeImmutable|string|null $since Absolute date/time, or a relative window such as `24h`, `7d`, `30m`
     */
    public function __construct(
        ?string $sku = null,
        ?string $order = null,
        ?string $profile = null,
        \DateTimeImmutable|string|null $since = null,
        array $sections = []
    ) {
        $this->sku = self::clean($sku);
        $this->order = self::clean($order);
        $this->profile = self::clean($profile);
        $this->since = is_string($since) ? self::parseSince($since) : $since;
        $this->sections = array_values(array_filter(array_map('trim', $sections)));
    }

    public function getSku(): ?string
    {
        return $this->sku;
    }

    public function getOrder(): ?string
    {
        return $this->order;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function getSince(): ?\DateTimeImmutable
    {
        return $this->since;
    }

    public function getSections(): array
    {
        return $this->sections;
    }

    public function isEmpty(): bool
    {
        return $this->sku === null
            && $this->order === null
            && $this->profile === null
            && $this->since === null
            && !$this->sections;
    }

    public function matchesProfile(int|string|null $profileId, ?string $typeId): bool
    {
        if ($this->profile === null) {
            return true;
        }

        if ($profileId !== null && (string) $profileId === $this->profile) {
            return true;
        }

        return $typeId !== null && strcasecmp($typeId, $this->profile) === 0;
    }

    public function isSince(?string $timestamp): bool
    {
        if ($this->since === null) {
            return true;
        }

        if ($timestamp === null || $timestamp === '') {
            return false;
        }

        $time = strtotime($timestamp);
        return $time !== false && $time >= $this->since->getTimestamp();
    }

    public function toArray(): array
    {
        return array_filter([
            'sku' => $this->sku,
            'order' => $this->order,
            'profile' => $this->profile,
            'since' => $this->since?->format(\DateTimeInterface::ATOM),
            'sections' => $this->sections ?: null,
        ], static fn ($value) => $value !== null);
    }

    /**
     * `24h`, `7d`, `90m` or anything strtotime() understands. Null when unparsable.
     */
    public static function parseSince(?string $value): ?\DateTimeImmutable
    {
        $value = self::clean($value);
        if ($value === null) {
            return null;
        }

        if (preg_match('/^(\d+)\s*([mhdw])$/i', $value, $m)) {
            $unit = ['m' => 'minutes', 'h' => 'hours', 'd' => 'days', 'w' => 'weeks'][strtolower($m[2])];
            return new \DateTimeImmutable(sprintf('-%d %s', (int) $m[1], $unit), new \DateTimeZone('UTC'));
        }

        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);
        return $value === '' ? null : $value;
    }
}
