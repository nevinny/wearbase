<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BrandIntakeRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:brand:intake-audit', description: 'Сверка саморегистраций без изменений, JSON Lines')]
final class BrandIntakeAuditCommand extends Command
{
    public function __construct(private readonly BrandIntakeRepository $intake)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->intake->audit() as $row) {
            // Стабильный порядок полей для построчной сверки двух выгрузок.
            ksort($row);
            $output->writeln(json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
