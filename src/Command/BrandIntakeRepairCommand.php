<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BrandIntakeRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:brand:intake-repair', description: 'Снять флаг публикации с удалённых объединённых дублей. По умолчанию только просмотр.')]
final class BrandIntakeRepairCommand extends Command
{
    public function __construct(private readonly BrandIntakeRepository $intake)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply-from', null, InputOption::VALUE_REQUIRED, 'Применить проверенные строки из сохранённого JSONL предпросмотра');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $input->getOption('apply-from');
        if ($file === null) {
            foreach ($this->intake->audit() as $row) {
                if (in_array('clear_duplicate_pending', $row['proposals'], true)) {
                    $output->writeln(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
                }
            }

            return self::SUCCESS;
        }
        if (!is_file($file) || !is_readable($file)) {
            return self::INVALID;
        }
        $snapshot = [];
        foreach (new \SplFileObject($file) as $line) {
            if (trim((string) $line) !== '') {
                $snapshot[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        $ids = $this->intake->clearDuplicatePending($snapshot);
        $output->writeln(json_encode(['changed' => $ids], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
