<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BrandRepository;
use App\Repository\BrandTrafficRepository;
use App\Service\BrandReportInbox;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Twig\Environment;

#[AsCommand(name: 'app:brand:publication-reports', description: 'Запрошенные отчёты по опубликованным карточкам')]
final class BrandPublicationReportsCommand extends Command
{
    public function __construct(
        private readonly BrandReportInbox $inbox,
        private readonly BrandRepository $brands,
        private readonly BrandTrafficRepository $traffic,
        private readonly ClockInterface $clock,
        private readonly Environment $twig,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только проверить сроки и наличие данных');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failed = false;
        $now = $this->clock->now();
        foreach ($this->inbox->publicationRequests() as $row) {
            $published = new \DateTimeImmutable($row['published_at']);
            $followup = $published->modify('+'.$this->inbox->followupDay.' days') <= $now;
            if ($followup) {
                if (!$row['recurring_requested'] || !$row['recurring_confirmed_at'] || $row['recurring_unsubscribed_at'] || $row['recurring_sent_at']) {
                    continue;
                }
            } elseif (!$row['publication_requested_at'] || $row['publication_sent_at']
                || $published->modify('+'.$this->inbox->firstDay.' days') > $now) {
                continue;
            }
            $purpose = $followup ? BrandReportInbox::RECURRING : BrandReportInbox::ONE_OFF;
            $brand = $this->brands->find($row['brand_id']);
            try {
                $through = $now->modify('-1 day');
                $from = max($published, $now->modify('-'.BrandTrafficRepository::REPORT_DAYS.' days'));
                $summary = $this->traffic->summary($brand->getId(), $from, $through);
                if (!array_filter(array_column($summary['metrics'], 'value'), static fn ($value) => $value !== null)) {
                    $output->writeln('Нет данных для заявки №'.$row['id']);
                    continue;
                }
                $html = $this->twig->render('emails/brand_traffic.html.twig', compact('brand', 'summary'));
                if ($input->getOption('dry-run')) {
                    $output->writeln(sprintf('№%d · %s · %s — %s', $row['id'], $purpose, $summary['start'], $summary['end']));
                    continue;
                }
                $sent = $this->inbox->sendReport((int) $row['id'], $brand, $row['email'], $purpose,
                    'Статистика карточки «'.$brand->getTitle().'»', $html, true);
                $output->writeln('№'.$row['id'].($sent ? ' · отправлено' : ' · пропущено'));
            } catch (\Throwable $e) {
                $failed = true;
                $output->writeln(sprintf('Ошибка по заявке №%d (%s)', $row['id'], $e::class));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
