<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\ResourceModel\Snapshot;

use Byte8\PlentyHorizon\Model\ResourceModel\Snapshot as SnapshotResource;
use Byte8\PlentyHorizon\Model\Snapshot;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;

class Collection extends AbstractCollection
{
    protected $_idFieldName = 'entity_id';

    protected function _construct(): void
    {
        $this->_init(Snapshot::class, SnapshotResource::class);
    }
}
