<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Command;

use Maidemde\TypovigilAgent\Service\ReportSender;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reports on demand, whether or not anything changed. A deploy does not need
 * it: extension:setup reports changed versions by itself, see PackageChangeListener.
 */
final class SendReportCommand extends Command
{
    public function __construct(private readonly ReportSender $reportSender)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failure = $this->reportSender->attempt();
        $output->writeln($failure === null ? '<info>Report sent.</info>' : '<comment>Report not sent: ' . OutputFormatter::escape($failure) . '</comment>');

        return $failure === null ? Command::SUCCESS : Command::FAILURE;
    }
}
