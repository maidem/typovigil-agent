<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\EventListener;

use Maidemde\TypovigilAgent\Service\HubConnection;
use Maidemde\TypovigilAgent\Service\ReportSchedule;
use Maidemde\TypovigilAgent\Service\ReportSender;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Package\Event\AfterPackageActivationEvent;
use TYPO3\CMS\Core\Package\Event\AfterPackageDeactivationEvent;
use TYPO3\CMS\Core\Package\Event\PackageInitializationEvent;

/**
 * Reports immediately when the installed extensions or their versions change,
 * so the hub does not show a stale picture for up to a day after an update.
 */
final class PackageChangeListener
{
    /**
     * With EXT:extensionmanager installed, extension:setup announces every
     * package one by one. An unreachable hub must cost one timeout, not one per package.
     */
    private bool $hubFailed = false;

    public function __construct(
        private readonly ReportSender $reportSender,
        private readonly HubConnection $connection,
        private readonly ReportSchedule $schedule,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * extension:setup, and with it every deploy. Also the only moment at which
     * a composer update of an already active package can be noticed.
     */
    #[AsEventListener('typovigil-agent/package-initialized')]
    public function onInitialization(PackageInitializationEvent $event): void
    {
        if ($event->getExtensionKey() !== 'typovigil_agent' || $this->connection->resolve() === null) {
            return;
        }

        try {
            $this->schedule->ensure();
        } catch (\Throwable $e) {
            $this->logger->error('TypoVigil agent: could not create the scheduler task', ['exception' => $e->getMessage()]);
        }

        $this->report();
    }

    #[AsEventListener('typovigil-agent/package-activated')]
    public function onActivation(AfterPackageActivationEvent $event): void
    {
        $this->report();
    }

    #[AsEventListener('typovigil-agent/package-deactivated')]
    public function onDeactivation(AfterPackageDeactivationEvent $event): void
    {
        $this->report();
    }

    private function report(): void
    {
        if ($this->hubFailed || $this->connection->resolve() === null) {
            return;
        }

        $this->hubFailed = !$this->reportSender->send(onlyOnChange: true, timeout: ReportSender::LISTENER_TIMEOUT);
    }
}
