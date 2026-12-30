<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Campaign\NewYearAudience;
use App\Service\Campaign\NewYearGifts;
use App\Service\Campaign\NewYearMail;
use App\Service\Campaign\NewYearTracking;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: 'app:campaign:new-year-mail', description: 'Новогодние письма WEARBASE. Без флагов только подсчёт аудитории.')]
final class NewYearMailCommand extends Command
{
    public function __construct(
        private readonly NewYearAudience $audience,
        private readonly NewYearMail $mail,
        private readonly NewYearTracking $tracking,
        private readonly NewYearGifts $gifts,
        #[Autowire('%kernel.project_dir%')] private readonly string $root,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('preview', null, InputOption::VALUE_NONE, 'Сохранить оба письма в var/ny27 без доступа к базе')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Подсчитать аудиторию без записи и отправки')
            ->addOption('send', null, InputOption::VALUE_NONE, 'Отправить только 31 декабря по Москве')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Для отправки указать код кампании');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $send = $input->getOption('send');
        if ($send && ($input->getOption('preview') || $input->getOption('dry-run')
            || $input->getOption('confirm') !== NewYearTracking::CODE || $this->gifts->today() !== '2026-12-31'
            || !$this->mail->configured())) {
            $output->writeln('<error>Отправка заблокирована. Проверьте режим, подтверждение, дату, HTTPS и ключ RuSender.</error>');

            return Command::INVALID;
        }

        if ($input->getOption('preview')) {
            $files = new Filesystem();
            $dir = $this->root.'/var/ny27/';
            foreach (['postcard.jpg', 'instagram.png', 'telegram.png'] as $image) {
                $files->copy($this->root.'/public_html'.NewYearMail::ASSETS.$image, $dir.$image, true);
            }
            foreach (NewYearTracking::SEGMENTS as $segment) {
                $letter = $this->mail->render($segment);
                foreach (['html', 'txt'] as $format) {
                    $files->dumpFile($dir.$segment.'.'.$format, $letter[$format]);
                }
            }
            $output->writeln('Превью без отслеживания в '.$dir);

            return Command::SUCCESS;
        }

        $counts = array_fill_keys(NewYearTracking::SEGMENTS, 0);
        foreach ($this->audience->recipients() as [$user, $segment, $subscription]) {
            if ($send) {
                if ($this->gifts->today() !== '2026-12-31') {
                    return Command::FAILURE;
                }
                $token = $this->tracking->reserve($user, $segment);
                if (!$token) {
                    continue;
                }
                try {
                    $task = $this->mail->send(trim($user->getEmail()), $segment, $token, $subscription);
                    $this->tracking->sent($token, $task);
                } catch (\Throwable $e) {
                    $this->tracking->failed($token);
                    $output->writeln('<error>Остановлено. Проверьте резерв получателя до повтора. '.$e::class.'</error>');

                    return Command::FAILURE;
                }
            }
            ++$counts[$segment];
        }
        $output->writeln(sprintf('%s brand=%d customer=%d', $send ? 'RuSender' : 'DRY RUN', $counts['brand'], $counts['customer']));

        return Command::SUCCESS;
    }
}
