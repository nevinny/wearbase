<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BrandIntakeRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:brand:intake-audit', description: 'Сверка саморегистраций без изменений, JSON Lines')]
final class BrandIntakeAuditCommand extends Command
{
    public function __construct(private readonly BrandIntakeRepository $intake, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('weekly', null, InputOption::VALUE_NONE, 'Семь суток с момента регистрации, по неделям');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = $input->getOption('weekly') ? $this->intake->weekly($this->clock->now()) : $this->intake->audit();
        foreach ($rows as $row) {
            // Стабильный порядок полей для построчной сверки двух выгрузок.
            ksort($row);
            $output->writeln(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
