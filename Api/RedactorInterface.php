<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Api;

/**
 * The single gate every diagnostic bundle passes before it is stored or
 * printed. Removes personal data and credentials.
 */
interface RedactorInterface
{
    public const PLACEHOLDER = '[redacted]';

    /**
     * Recursively redact an array, object or scalar. Arrays keep their shape.
     */
    public function redact(mixed $data): mixed;
}
