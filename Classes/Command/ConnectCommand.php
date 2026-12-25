<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Command;

use Maidemde\TypovigilAgent\Service\HubConnection;
use Maidemde\TypovigilAgent\Service\ReportSchedule;
use Maidemde\TypovigilAgent\Service\ReportSender;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Connects this installation to a hub in one step: sends a first report,
 * remembers the connection once the hub accepted it, creates the daily task.
 */
final class ConnectCommand extends Command
{
    public function __construct(
        private readonly ReportSender $reportSender,
        private readonly HubConnection $connection,
        private readonly ReportSchedule $schedule,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('hub-url', InputArgument::REQUIRED, 'URL of the TypoVigil hub, e.g. https://hub.example.org')
            ->addArgument('token', InputArgument::OPTIONAL, 'Access token of the project. Asked for when left out, which keeps it out of the shell history');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hubUrl = rtrim(trim((string)$input->getArgument('hub-url')), '/');
        $token = trim((string)($input->getArgument('token') ?? $io->askHidden('Access token')));
        if ($token === '') {
            $io->error('No access token given.');

            return Command::FAILURE;
        }

        $failure = $this->reportSender->attempt(connection: [$hubUrl, $token]);
        if ($failure !== null) {
            $io->error(['Not connected, nothing was saved.', $failure]);

            return Command::FAILURE;
        }

        $this->connection->store($hubUrl, $token);
        $io->success(sprintf('Connected. %s has received the first report.', $hubUrl));

        if ($this->connection->isSetByEnvironment()) {
            $io->note('TYPOVIGIL_AGENT_HUB_URL and TYPOVIGIL_AGENT_TOKEN are set here and take precedence over the connection just saved.');
        }

        try {
            Bootstrap::initializeBackendAuthentication();
            $scheduled = $this->schedule->ensure(evenIfDeleted: true);
        } catch (\Throwable $e) {
            $scheduled = false;
            $io->writeln($e->getMessage());
        }
        if (!$scheduled) {
            $io->warning('The daily scheduler task could not be created. Run "typo3 extension:setup" and then this command again.');

            return Command::FAILURE;
        }
        $io->writeln('The daily scheduler task is set up.');

        if (!$this->schedule->isCronRunning()) {
            $io->warning('No cron job has run the TYPO3 scheduler within the last hour. Without one the daily report is never sent. Add this line to the crontab of the web server user:');
            $io->writeln(sprintf('* * * * * %s %s/typo3 scheduler:run', PHP_BINARY, $this->binaryPath()));
        }

        return Command::SUCCESS;
    }

    private function binaryPath(): string
    {
        // The path this very command was started with, vendor/bin/typo3 in most projects.
        $script = realpath((string)($_SERVER['argv'][0] ?? ''));

        return $script === false ? Environment::getProjectPath() . '/vendor/bin' : dirname($script);
    }
}
