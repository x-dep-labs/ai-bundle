<?php

declare(strict_types=1);

namespace XDep\AiBundle\Command;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\AiBundle\Conversation\DoctrineConversationStore;

/**
 * Удаляет переписку старше срока хранения из таблицы модуля. Запускается по расписанию; срок задаёт бизнес.
 *
 * @internal служебный член модуля, проекту не нужен
 *
 * @deprecated since 2.1, use x-dep/chat-bundle; removed in 3.0
 */
#[AsCommand(name: 'xdep:ai:conversations:purge', description: 'Удаляет переписку старше срока хранения (conversation_store: doctrine)')]
final class PurgeConversationsCommand extends Command
{
    public function __construct(private readonly DoctrineConversationStore $store, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('older-than-days', null, InputOption::VALUE_REQUIRED, 'Удалить сообщения старше стольких дней');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('older-than-days');
        if (!\is_string($days) || !ctype_digit($days) || (int) $days < 1) {
            $output->writeln('<error>Укажите срок: --older-than-days=N, где N — целое число дней от 1.</error>');

            return Command::INVALID;
        }
        $deleted = $this->store->purgeOlderThan($this->clock->now()->modify('-'.(int) $days.' days'));
        $output->writeln(\sprintf('Удалено сообщений: %d.', $deleted));

        return Command::SUCCESS;
    }
}
