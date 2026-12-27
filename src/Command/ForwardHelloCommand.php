<?php

declare(strict_types=1);

namespace App\Command;

use App\Notification\EmailNotifier;
use App\Notification\TelegramNotifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'app:mail:forward-hello', description: 'Переслать входящие WEARBASE и уведомить администраторов')]
final class ForwardHelloCommand extends Command
{
    public function __construct(
        private readonly EmailNotifier $addresses,
        private readonly MailerInterface $mailer,
        private readonly TelegramNotifier $telegram,
        #[Autowire('%env(ADMIN_TELEGRAM_CHAT_ID)%')] private readonly string $chatId,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('maildir', InputArgument::REQUIRED, 'Абсолютный путь к .maildir')
            ->addOption('init', null, InputOption::VALUE_NONE, 'Один раз исключить историю cur без отправки')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Показать план без отправок и записей');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = realpath($input->getArgument('maildir'));
        if (!$dir || !is_readable("$dir/cur") || !is_readable("$dir/new")) {
            throw new \RuntimeException('Maildir недоступен.');
        }
        $state = $dir.'.wearbase';
        $init = $input->getOption('init');
        $dry = $input->getOption('dry-run');
        if ($init && !$dry && !is_dir($state) && !mkdir($state, 0700)) {
            return self::FAILURE;
        }
        if ($init === is_file("$state/ready")) {
            throw new \RuntimeException($init ? 'История уже учтена.' : 'Сначала выполните --init.');
        }
        $lock = fopen($dir, 'r');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln('Maildir уже обрабатывается.');
            return self::FAILURE;
        }
        $failed = $count = 0;
        try {
            // Веб-почта может переместить письмо из new в cur до запуска cron.
            foreach ($init ? ['cur'] : ['new', 'cur'] as $folder) {
                foreach (new \FilesystemIterator("$dir/$folder") as $file) {
                    if (!$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    $name = explode(':2,', $file->getFilename(), 2)[0];
                    $id = hash('sha256', $name);
                    $prefix = "$state/$id";
                    if (is_file("$prefix.done")) {
                        continue;
                    }
                    ++$count;
                    try {
                        if (!$init && !$this->deliver($file->getPathname(), $prefix, $dry, $output)) {
                            ++$failed;
                            continue;
                        }
                        if (!$dry) {
                            $this->mark("$prefix.done");
                        }
                    } catch (\Throwable $e) {
                        ++$failed;
                        $output->writeln('Ошибка обработки '.substr($id, 0, 12).' '.$e::class);
                    }
                }
            }
            if ($init && !$dry && !$failed) {
                $this->mark("$state/ready");
            }
        } finally {
            fclose($lock);
        }
        $output->writeln(sprintf('%s examined=%d failed=%d', $dry ? 'dry-run' : ($init ? 'init' : 'forward'), $count, $failed));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function mark(string $path): void
    {
        if (!touch($path)) {
            throw new \RuntimeException('Не удалось сохранить состояние пересылки.');
        }
    }

    private function deliver(string $path, string $prefix, bool $dry, OutputInterface $output): bool
    {
        $from = $this->addresses->fromAddress();
        $process = new Process(['python3', '-I', __DIR__.'/../../ops/read_inbox.py', $path, $from->getAddress()]);
        $data = json_decode($process->mustRun()->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        if ($data['skip']) {
            return true;
        }
        $id = substr(basename($prefix), 0, 24);
        $mail = !is_file("$prefix.mail");
        $alert = $data['alert'] && !is_file("$prefix.telegram");
        if ($dry) {
            $output->writeln(sprintf('%s mail=%d telegram=%d', $id, $mail, $alert));
            return true;
        }
        if ($mail) {
            try {
                $message = (new Email())->from($from)->to($this->addresses->getAdminEmail())
                    ->subject('[hello@] '.$data['subject'])
                    ->text("От: {$data['from']}\nТема: {$data['subject']}\nДата: {$data['date']}\n\n{$data['text']}");
                if ($data['alert'] && filter_var($data['sender'], FILTER_VALIDATE_EMAIL)) {
                    $message->replyTo($data['sender']);
                }
                $message->getHeaders()->addTextHeader('X-Wearbase-Forward-Key', 'fwd-'.$id);
                $this->mailer->send($message);
                $this->mark("$prefix.mail");
                $mail = false;
            } catch (\Throwable $e) {
                $output->writeln("$id mail failed ".$e::class);
            }
        }
        if ($alert) {
            $summary = htmlspecialchars($data['from']."\n".$data['subject'], ENT_QUOTES | ENT_SUBSTITUTE);
            if ($this->telegram->send($this->chatId, "📨 Новое письмо WEARBASE\n<code>$summary</code>")) {
                $this->mark("$prefix.telegram");
                $alert = false;
            } else {
                $output->writeln("$id telegram failed");
            }
        }

        return !$mail && !$alert;
    }
}
