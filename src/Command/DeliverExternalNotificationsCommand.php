<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ExternalNotificationOutbox;
use App\Entity\BrandModeration;
use App\Entity\Brand;
use App\Entity\BrandUser;
use App\Service\Moderation\ModerationOwnerNotifier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use App\Entity\Notification;
use App\Notification\EmailNotifier;
use App\Notification\TelegramNotifier;
use App\Notification\WebPushPublisherInterface;
use App\Repository\ExternalNotificationOutboxRepository;
use App\Repository\NotificationSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:notification:deliver-outbox', description: 'Deliver pending external notification outbox messages')]
class DeliverExternalNotificationsCommand extends Command
{
    public function __construct(
        private readonly ExternalNotificationOutboxRepository $outbox,
        private readonly NotificationSettingsRepository $settings,
        private readonly EmailNotifier $email,
        private readonly TelegramNotifier $telegram,
        private readonly WebPushPublisherInterface $webPush,
        private readonly EntityManagerInterface $em,
        private readonly ?ModerationOwnerNotifier $owners = null,
        #[Autowire('%env(int:OWNER_REMINDER_WINDOW_HOURS)%')] private readonly ?int $window = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum messages', '100')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report pending messages without claiming or sending them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, min(1000, (int) $input->getOption('limit')));
        if ($input->getOption('dry-run')) {
            $count = $this->outbox->count(['status' => ExternalNotificationOutbox::STATUS_PENDING]);
            $output->writeln(sprintf('%d pending external notification(s).', $count));
            return Command::SUCCESS;
        }

        $sent = $retried = 0;
        for ($i = 0; $i < $limit; ++$i) {
            $now = new \DateTimeImmutable();
            $message = $this->outbox->claimNext($now);
            if ($message === null) {
                break;
            }

            $review = null;
            $reminder = preg_match('/^onboarding:(\d+):(\d+):(\w+):/', $message->getDedupeKey(), $parts);
            try {
                if ($reminder) {
                    $review = $this->em->find(BrandModeration::class, (int) $parts[1]);
                }
                if (!$this->isStillEnabled($message)
                    || ($reminder && !$this->isCurrentReminder($message, $review, (int) $parts[2], $parts[3], $now))) {
                    $message->markSent($now);
                    $ok = true;
                } else {
                    $ok = $this->deliver($message);
                    $ok ? $message->markSent($now) : $message->retry($now, 'Notifier returned false', $reminder ? 1 : ExternalNotificationOutbox::MAX_ATTEMPTS);
                }
            } catch (\Throwable $e) {
                $ok = false;
                $message->retry($now, $e->getMessage(), $reminder ? 1 : ExternalNotificationOutbox::MAX_ATTEMPTS);
            }
            if (!$ok && $review && $message->getChannel() === Notification::CHANNEL_EMAIL) {
                $review->setOwnerReminderHour(null);
            }
            $this->em->flush();
            $ok ? ++$sent : ++$retried;
        }

        $output->writeln(sprintf('%d sent/skipped, %d scheduled for retry.', $sent, $retried));
        return Command::SUCCESS;
    }

    private function isCurrentReminder(ExternalNotificationOutbox $message, ?BrandModeration $review, int $hour, string $field, \DateTimeImmutable $now): bool
    {
        if (!$review || !$this->window || $review->getCreatedAt()->modify('+'.($hour + $this->window).' hours') <= $now) {
            return false;
        }
        $this->em->refresh($review);
        $this->em->refresh($message->getRecipient());
        $action = $this->owners?->reminderAction($review);
        if (!$action || $action[0] !== $message->getRecipient() || $action[1] !== $field || $review->getOwnerReminderHour() !== $hour) {
            return false;
        }
        $payload = $message->getPayload();

        return $message->getChannel() !== Notification::CHANNEL_EMAIL
            || ($payload['to'] === $action[0]->getEmail()
                && ($field !== 'verify' || str_contains($payload['html'], $action[0]->getEmailVerificationToken())));
    }

    private function isStillEnabled(ExternalNotificationOutbox $message): bool
    {
        if (preg_match('/^brand_published:(\d+):/', $message->getDedupeKey(), $matches)) {
            $brand = $this->em->find(Brand::class, (int) $matches[1]);
            $owner = $message->getRecipient();
            if (!$brand || !$brand->isPublished() || $brand->isMerged()
                || !$this->em->getRepository(BrandUser::class)->findOneBy(['brand' => $brand, 'user' => $owner, 'role' => BrandUser::ROLE_OWNER])?->isAccepted()
                || ($message->getChannel() === Notification::CHANNEL_EMAIL && $message->getPayload()['to'] !== $owner->getEmail())) {
                return false;
            }
        }
        $settings = $this->settings->findOneBy([
            'user' => $message->getRecipient(),
            'eventType' => $message->getNotificationType(),
        ]);
        if ($settings === null) {
            return $message->getChannel() === Notification::CHANNEL_EMAIL;
        }
        return match ($message->getChannel()) {
            Notification::CHANNEL_EMAIL => $settings->isChannelEmail(),
            Notification::CHANNEL_TELEGRAM => $settings->isChannelTelegram(),
            Notification::CHANNEL_PUSH => $settings->isChannelPush(),
            default => false,
        };
    }

    private function deliver(ExternalNotificationOutbox $message): bool
    {
        $payload = $message->getPayload();
        if ($message->getChannel() === Notification::CHANNEL_EMAIL) {
            return $this->email->sendHtml((string) $payload['to'], (string) $payload['name'], (string) $payload['subject'], (string) $payload['html']);
        }
        if ($message->getChannel() === Notification::CHANNEL_TELEGRAM) {
            return $this->telegram->send((string) $payload['chatId'], (string) $payload['text']);
        }
        if ($message->getChannel() === Notification::CHANNEL_PUSH) {
            return $this->webPush->send($message->getRecipient(), $payload);
        }
        throw new \LogicException('Unsupported external notification channel.');
    }
}
