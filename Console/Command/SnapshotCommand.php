<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Console\Command;

use Byte8\PlentyHorizon\Api\Data\SnapshotInterface;
use Byte8\PlentyHorizon\Api\SnapshotManagementInterface;
use Byte8\PlentyHorizon\Model\Snapshot\Filters;
use Byte8\PlentyHorizon\Model\Snapshot\FiltersFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Print the redacted diagnostic snapshot: the stored one by default, a fresh
 * one with --refresh. Focus filters narrow the output without touching the
 * database.
 */
class SnapshotCommand extends AbstractSupportCommand
{
    private const COMMAND_NAME = 'byte8:support:snapshot';
    private const OPTION_REFRESH = 'refresh';
    private const OPTION_SUMMARY = 'summary';
    private const OPTION_SKU = 'sku';
    private const OPTION_ORDER = 'order';
    private const OPTION_PROFILE = 'profile';
    private const OPTION_SINCE = 'since';
    private const OPTION_SECTION = 'section';

    public function __construct(
        private readonly SnapshotManagementInterface $snapshotManagement,
        private readonly FiltersFactory $filtersFactory,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Print the redacted diagnostic snapshot of the PlentyONE connector as JSON.')
            ->addOption(self::OPTION_REFRESH, 'r', InputOption::VALUE_NONE, 'Build and store a new snapshot first')
            ->addOption(self::OPTION_SUMMARY, 's', InputOption::VALUE_NONE, 'Print the summary counts only')
            ->addOption(self::OPTION_SKU, null, InputOption::VALUE_REQUIRED, 'Focus on one SKU')
            ->addOption(self::OPTION_ORDER, null, InputOption::VALUE_REQUIRED, 'Focus on one order (increment id or entity id)')
            ->addOption(self::OPTION_PROFILE, null, InputOption::VALUE_REQUIRED, 'Focus on one profile (entity id or type id, e.g. plenty_item_import)')
            ->addOption(self::OPTION_SINCE, null, InputOption::VALUE_REQUIRED, 'Only entries newer than this: 2h, 7d, or a date/time')
            ->addOption(self::OPTION_SECTION, null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these sections (repeatable)');
        $this->addCompactOption();
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $since = $input->getOption(self::OPTION_SINCE);
        if ($since !== null && Filters::parseSince($since) === null) {
            return $this->fail($output, sprintf('Cannot parse --since "%s". Use 2h, 7d or a date/time.', $since));
        }

        /** @var Filters $filters */
        $filters = $this->filtersFactory->create([
            'sku' => $input->getOption(self::OPTION_SKU),
            'order' => $input->getOption(self::OPTION_ORDER),
            'profile' => $input->getOption(self::OPTION_PROFILE),
            'since' => $since,
            'sections' => $input->getOption(self::OPTION_SECTION),
        ]);

        if ($input->getOption(self::OPTION_REFRESH)) {
            $snapshot = $this->snapshotManagement->refresh(SnapshotInterface::SOURCE_CLI);
            $this->note($output, sprintf('Snapshot #%d built in %d ms (%s).', $snapshot->getEntityId(), $snapshot->getDurationMs(), $snapshot->getStatus()));
        } else {
            $snapshot = $this->snapshotManagement->getLatest();
            if ($snapshot === null) {
                $this->note($output, 'No stored snapshot yet; building one.');
                $snapshot = $this->snapshotManagement->refresh(SnapshotInterface::SOURCE_CLI);
            } else {
                $this->note($output, sprintf('Stored snapshot #%d from %s UTC. Use --refresh for a new one.', $snapshot->getEntityId(), $snapshot->getGeneratedAt()));
            }
        }

        if ($input->getOption(self::OPTION_SUMMARY)) {
            $this->writeJson($input, $output, ['snapshot_id' => $snapshot->getEntityId(), 'status' => $snapshot->getStatus()] + $snapshot->getSummary());

            return Command::SUCCESS;
        }

        $payload = $snapshot->getPayload();
        if (!$filters->isEmpty()) {
            $payload = $this->snapshotManagement->applyFilters($payload, $filters);
        }

        $this->writeJson($input, $output, $payload);

        return Command::SUCCESS;
    }
}
