<?php

declare(strict_types=1);

namespace XDep\AiBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Эталонный набор реплик: каждая прогоняется через навык несколько раз, исход сверяется с ожидаемым.
 *
 * Нужен перед каждой правкой промпта, описания инструмента или порога классификатора: модель отвечает не одинаково,
 * и одна удачная проба руками ничего не доказывает. Прогон обращается к настоящей модели и стоит денег —
 * у команды есть потолок расхода.
 *
 * Файл набора — PHP, возвращает список: ['name' => ..., 'text' => ..., 'history' => [...], 'images' => [...], 'expect' => ['sources', ...]].
 * «images» — пути к фото относительно файла набора; с фото текст может быть пустым. По таким случаям после таблицы
 * печатается блок «Фото»: время хода, модель осмотра, вердикт и наблюдение по каждому фото.
 * Исход записывается так: «sources» — ответ по сведениям, «talk» — ответ без сведений, «handoff» — передано
 * специалисту, «refused:причина», «failed:причина»; показанные инструменты дописываются через плюс: «talk+show_my_orders».
 */
#[AsCommand(name: 'xdep:ai:eval', description: 'Прогоняет эталонный набор реплик через навык и сверяет исходы с ожидаемыми')]
final class EvalCommand extends Command
{
    public function __construct(
        private readonly TurnRunner $turns,
        private readonly SkillRegistry $skills,
        private readonly string $projectDir,
        private readonly CallJournal $journal,
        private readonly Admission $admission,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('skill', InputArgument::REQUIRED, 'Ключ навыка');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Файл набора; по умолчанию config/ai_eval/<навык>.php');
        $this->addOption('runs', null, InputOption::VALUE_REQUIRED, 'Сколько раз прогнать каждую реплику', '3');
        $this->addOption('max-rub', null, InputOption::VALUE_REQUIRED, 'Потолок расхода на прогон, ₽', '3');
        $this->addOption('only', null, InputOption::VALUE_REQUIRED, 'Только реплики, в названии которых есть эта строка');
        $this->addOption('json', null, InputOption::VALUE_REQUIRED, 'Записать каждый ход (исход, turn_id, время, вердикты фото) в этот файл JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $skill = (string) $input->getArgument('skill');
        if (!$this->skills->has($skill)) {
            $output->writeln('Такого навыка нет.');

            return Command::INVALID;
        }
        $file = $input->getOption('file') ?? $this->projectDir.'/config/ai_eval/'.$skill.'.php';
        if (!is_file($file)) {
            $output->writeln('Файла набора нет: '.$file);

            return Command::INVALID;
        }
        $only = $input->getOption('only');
        $base = \dirname((string) realpath($file));
        $cases = array_values(array_filter((array) require $file, static fn (array $case): bool => null === $only || str_contains($case['name'], $only)));
        $runs = max(1, (int) $input->getOption('runs'));
        $cap = (int) round(((float) str_replace(',', '.', (string) $input->getOption('max-rub'))) * 1_000_000);
        $output->writeln(\sprintf('Реплик: %d, прогонов каждой: %d, потолок расхода: %s ₽.', \count($cases), $runs, number_format($cap / 1e6, 2, ',', ' ')));

        $spent = 0;
        $costPending = false;
        $failed = 0;
        $unstable = 0;
        $rows = [];
        $turns = [];
        $model = $this->skills->get($skill)->images['model'] ?? null;
        // Прогон идёт под собственной меткой и потолком: допуск пропускает вызовы эталонного набора только внутри такой кампании.
        $label = 'eval-'.bin2hex(random_bytes(8));
        $this->admission->withEvalBudget($label, max(1, $cap), function () use ($cases, $runs, $cap, $skill, $label, $base, $model, $output, &$spent, &$costPending, &$failed, &$unstable, &$rows, &$turns): void {
            foreach ($cases as $case) {
                $seen = [];
                $images = array_values(array_map(static fn (string $path): Image => Image::fromFile($base.'/'.$path), $case['images'] ?? []));
                for ($run = 0; $run < $runs; ++$run) {
                    if ($spent >= $cap) {
                        $output->writeln('Потолок расхода достигнут, прогон остановлен. Итог ниже неполный.');
                        break 2;
                    }
                    $started = hrtime(true);
                    $result = $this->turns->rehearse($skill, $case['history'] ?? [], $case['text'] ?? '', Subject::guest($label), images: $images);
                    $ms = intdiv(hrtime(true) - $started, 1_000_000);
                    $cost = $this->journal->turnCost($result->turnId);
                    $spent += $cost['cost_micro_rub'];
                    $costPending = $costPending || $cost['cost_pending'];
                    $seen[] = self::outcome($result);
                    $turns[] = [
                        'case' => $case['name'], 'run' => $run + 1, 'outcome' => self::outcome($result), 'turn_id' => $result->turnId, 'ms' => $ms,
                        'model' => [] === $images ? null : $model,
                        'images' => array_map(static fn (SeenImage $image): array => $image->toArray(), $result->images),
                    ];
                }
                $counts = array_count_values($seen);
                arsort($counts);
                $wrong = array_diff(array_keys($counts), $case['expect']);
                $failed += [] === $wrong ? 0 : 1;
                $unstable += \count($counts) > 1 ? 1 : 0;
                $rows[] = [
                    [] === $wrong ? 'да' : 'НЕТ',
                    $case['name'],
                    implode(' | ', $case['expect']),
                    implode(', ', array_map(static fn (string $o, int $n): string => $o.' ×'.$n, array_keys($counts), $counts)),
                ];
            }
        });

        (new Table($output))->setHeaders(['Сошлось', 'Реплика', 'Ожидается', 'Получено'])->setRows($rows)->render();
        $photos = array_filter($turns, static fn (array $turn): bool => null !== $turn['model']);
        if ([] !== $photos) {
            $output->writeln('Фото:');
            foreach ($photos as $turn) {
                $output->writeln(\sprintf('%s · %d · %d мс · %s · %s', $turn['case'], $turn['run'], $turn['ms'], $turn['model'], implode(' · ', array_map(
                    static fn (array $image): string => $image['verdict'].' '.json_encode($image['observation'] ?? (object) [], \JSON_UNESCAPED_UNICODE),
                    $turn['images'],
                ))));
            }
        }
        $json = $input->getOption('json');
        if (\is_string($json) && '' !== $json) {
            file_put_contents($json, json_encode($turns, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)."\n");
        }
        $output->writeln(\sprintf(
            'Сошлось: %d из %d. Исход менялся от прогона к прогону: %d. Потрачено: %s ₽.',
            \count($rows) - $failed, \count($rows), $unstable, number_format($spent / 1e6, 2, ',', ' '),
        ));

        if ($costPending) {
            $output->writeln('Расход части ходов ещё уточняется при сверке с провайдером.');
        }

        return 0 === $failed && \count($rows) === \count($cases) ? Command::SUCCESS : Command::FAILURE;
    }

    private static function outcome(TurnResult $result): string
    {
        $base = match ($result->status) {
            TurnResult::ANSWERED => [] !== $result->sources ? 'sources' : ('' !== $result->text ? 'talk' : ''),
            TurnResult::HANDOFF => 'handoff',
            default => $result->status.':'.($result->reason ?? ''),
        };

        return implode('+', array_filter([$base, ...array_map(static fn ($shown): string => $shown->tool, $result->shown)], static fn (string $part): bool => '' !== $part));
    }
}
