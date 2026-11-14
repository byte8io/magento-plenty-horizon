<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Console\Command;

use Byte8\PlentyHorizon\Api\KnowledgeInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Search the connector support knowledge, list its sections, or print one.
 */
class KnowledgeCommand extends AbstractSupportCommand
{
    private const COMMAND_NAME = 'byte8:support:knowledge';
    private const ARGUMENT_QUERY = 'query';
    private const OPTION_LIMIT = 'limit';
    private const OPTION_LIST = 'list';
    private const OPTION_SECTION = 'section';

    public function __construct(
        private readonly KnowledgeInterface $knowledge,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Search the PlentyONE connector support knowledge (sections of docs/knowledge/*.md).')
            ->addArgument(self::ARGUMENT_QUERY, InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Search words, e.g. "barcode muss ausgefüllt sein"')
            ->addOption(self::OPTION_LIMIT, 'l', InputOption::VALUE_REQUIRED, 'Maximum sections to return', '5')
            ->addOption(self::OPTION_LIST, null, InputOption::VALUE_NONE, 'List all sections without bodies')
            ->addOption(self::OPTION_SECTION, null, InputOption::VALUE_REQUIRED, 'Print one section by id (file#slug)');
        $this->addCompactOption();
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption(self::OPTION_LIST)) {
            $this->writeJson($input, $output, ['sections' => $this->knowledge->listSections()]);

            return Command::SUCCESS;
        }

        if ($id = $input->getOption(self::OPTION_SECTION)) {
            $section = $this->knowledge->getSection((string) $id);
            if ($section === null) {
                return $this->fail($output, sprintf('No knowledge section "%s". Use --list to see the ids.', $id));
            }
            $this->writeJson($input, $output, array_intersect_key($section, array_flip(['id', 'title', 'doc_title', 'module', 'tags', 'body'])));

            return Command::SUCCESS;
        }

        $query = trim(implode(' ', (array) $input->getArgument(self::ARGUMENT_QUERY)));
        if ($query === '') {
            return $this->fail($output, 'Give search words, --list, or --section=<id>.');
        }

        $results = $this->knowledge->search($query, max(1, (int) $input->getOption(self::OPTION_LIMIT)));
        $this->writeJson($input, $output, [
            'query' => $query,
            'results' => array_map(
                static fn (array $s) => array_intersect_key($s, array_flip(['id', 'title', 'doc_title', 'module', 'tags', 'score', 'body'])),
                $results
            ),
        ]);

        return Command::SUCCESS;
    }
}
