<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model\ResourceModel;

use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Snapshot extends AbstractDb
{
    public const TABLE_NAME = 'byte8_plenty_horizon_snapshot';

    protected function _construct(): void
    {
        $this->_init(self::TABLE_NAME, SnapshotInterface::ENTITY_ID);
    }

    /**
     * Delete every snapshot but the newest `$keep`.
     *
     * @return int Deleted rows
     */
    public function prune(int $keep): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), SnapshotInterface::ENTITY_ID)
            ->order(SnapshotInterface::ENTITY_ID . ' DESC')
            ->limit(PHP_INT_MAX, max(0, $keep));

        $ids = array_map('intval', $connection->fetchCol($select));
        if (!$ids) {
            return 0;
        }

        return $connection->delete($this->getMainTable(), [SnapshotInterface::ENTITY_ID . ' IN (?)' => $ids]);
    }
}
