<?php

declare(strict_types=1);

namespace XDep\AiBundle\Command;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\AiBundle\Guard\Period;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Journal\CostReconciler;

#[AsCommand(name: 'xdep:ai:reconcile', description: 'Дописывает из журнала провайдера итоговую стоимость вызовов')]
final class ReconcileCommand extends Command
{
    public function __construct(
        private readonly CostReconciler $reconciler,
        private readonly CallJournal $journal,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Сколько вызовов проверить за запуск', (string) CostReconciler::BATCH_SIZE);
        $this->addOption('rebuild-days', null, InputOption::VALUE_NONE, 'Починка: пересчитать дневные итоги расхода по журналу за текущие неделю и месяц. В обычной работе не нужно');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->reconciler->run(max(1, (int) $input->getOption('limit')));
        $output->writeln(\sprintf('Дописано: %d. Провайдер пока не отдал: %d. Провайдер не видел: %d.', $result['settled'], $result['left'], $result['unseen']));

        if ($input->getOption('rebuild-days')) {
            $now = $this->clock->now();
            $rows = $this->journal->rebuildDays(min(Period::start(Period::WEEK, $now), Period::start(Period::MONTH, $now)));
            $output->writeln(\sprintf('Дневные итоги пересчитаны по журналу: %d строк.', $rows));
        }

        return Command::SUCCESS;
    }
}
