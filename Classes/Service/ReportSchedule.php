<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Service;

use Maidemde\TypovigilAgent\Task\SendReportTask;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Scheduler\Domain\Repository\SchedulerTaskRepository;
use TYPO3\CMS\Scheduler\Execution;

/**
 * Creates the daily scheduler task, so nobody has to do it by hand.
 */
final readonly class ReportSchedule
{
    private const TABLE = 'tx_scheduler_task';
    private const CRON_SILENT_AFTER = 3600;

    public function __construct(
        private ConnectionPool $connectionPool,
        private SchedulerTaskRepository $tasks,
        private Registry $registry,
    ) {}

    /**
     * Needs an initialized backend user: TYPO3 14 writes the task through the DataHandler.
     *
     * @param bool $evenIfDeleted Create the task again although someone deleted it
     * @return bool true when a task exists afterwards, or was deleted on purpose
     */
    public function ensure(bool $evenIfDeleted = false): bool
    {
        if ($this->taskExists(!$evenIfDeleted)) {
            return true;
        }

        $execution = new Execution();
        $execution->setStart(time());
        $execution->setInterval(0);
        $execution->setEnd(0);
        $execution->setMultiple(false);
        // A cron expression, because TYPO3 14 drops a plain interval when a task is created
        // through the API. The current time of day spreads the reports to one hub over the day.
        $execution->setCronCmd(sprintf('%d %d * * *', date('i'), date('G')));

        $task = GeneralUtility::makeInstance(SendReportTask::class);
        $task->setExecution($execution);
        $task->setTaskGroup(0);
        $task->setDescription('');

        return $this->tasks->add($task);
    }

    /**
     * Whether something calls scheduler:run regularly. Without that no task ever runs.
     */
    public function isCronRunning(): bool
    {
        $lastRun = $this->registry->get('tx_scheduler', 'lastRun');

        return is_array($lastRun)
            && ($lastRun['type'] ?? '') === 'cron'
            && (int)($lastRun['end'] ?? 0) > time() - self::CRON_SILENT_AFTER;
    }

    private function taskExists(bool $countDeleted): bool
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $qb->getRestrictions()->removeAll();

        // The column tasktype is new in TYPO3 14. Tasks from before the upgrade
        // carry only the serialized object until the upgrade wizard has run.
        $isThisTask = [$qb->expr()->like('serialized_task_object', $qb->createNamedParameter('%TypovigilAgent%SendReportTask%'))];
        if ((new Typo3Version())->getMajorVersion() >= 14) {
            $isThisTask[] = $qb->expr()->eq('tasktype', $qb->createNamedParameter(SendReportTask::class));
        }

        $qb->count('uid')->from(self::TABLE)->where($qb->expr()->or(...$isThisTask));
        if (!$countDeleted) {
            $qb->andWhere($qb->expr()->eq('deleted', 0));
        }

        return (int)$qb->executeQuery()->fetchOne() > 0;
    }
}
