<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Console\Command;

use Byte8\PlentyHorizon\Api\ExplainServiceInterface;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Print the evidence the connector holds for one SKU, order or profile, with
 * the knowledge sections that match its problems.
 */
class ExplainCommand extends AbstractSupportCommand
{
    private const COMMAND_NAME = 'byte8:support:explain';

    public function __construct(
        private readonly ExplainServiceInterface $explainService,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Print everything the connector knows about one SKU, order or profile as JSON.')
            ->addOption(ExplainServiceInterface::KIND_SKU, null, InputOption::VALUE_REQUIRED, 'Explain a SKU')
            ->addOption(ExplainServiceInterface::KIND_ORDER, null, InputOption::VALUE_REQUIRED, 'Explain an order (increment id or entity id)')
            ->addOption(ExplainServiceInterface::KIND_PROFILE, null, InputOption::VALUE_REQUIRED, 'Explain a profile (entity id or type id)');
        $this->addCompactOption();
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $given = [];
        foreach ($this->explainService->getKinds() as $kind) {
            $value = $input->getOption($kind);
            if ($value !== null && trim((string) $value) !== '') {
                $given[$kind] = trim((string) $value);
            }
        }

        if (count($given) !== 1) {
            return $this->fail($output, sprintf(
                'Give exactly one of --%s.',
                implode(', --', $this->explainService->getKinds())
            ));
        }

        $kind = array_key_first($given);
        try {
            $result = $this->explainService->explain($kind, $given[$kind]);
        } catch (LocalizedException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $this->writeJson($input, $output, $result);

        return Command::SUCCESS;
    }
}
