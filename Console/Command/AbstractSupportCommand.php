<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * JSON output helpers shared by the support commands. Data goes to stdout as
 * JSON so it can be piped; notes go to stderr.
 */
abstract class AbstractSupportCommand extends Command
{
    protected const OPTION_COMPACT = 'compact';

    protected function addCompactOption(): void
    {
        $this->addOption(self::OPTION_COMPACT, 'c', InputOption::VALUE_NONE, 'Single-line JSON instead of pretty-printed');
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function writeJson(InputInterface $input, OutputInterface $output, array $data): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        if (!$input->getOption(self::OPTION_COMPACT)) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $output->writeln((string) json_encode($data, $flags), OutputInterface::OUTPUT_RAW);
    }

    protected function note(OutputInterface $output, string $message): void
    {
        $target = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $target->writeln('<comment>' . $message . '</comment>');
    }

    protected function fail(OutputInterface $output, string $message): int
    {
        $target = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $target->writeln('<error>' . $message . '</error>');

        return Command::FAILURE;
    }
}
