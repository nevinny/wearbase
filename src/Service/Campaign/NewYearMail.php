<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Mailer\RusenderApiTransport;
use App\Notification\EmailNotifier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;

final readonly class NewYearMail
{
    public const ASSETS = '/images/campaigns/ny2027/';

    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private EmailNotifier $notifier,
        private HttpClientInterface $client,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUrl,
        #[Autowire('%app.support_email%')] private string $support,
        #[Autowire('%env(default::RUSENDER_API_KEY)%')] private ?string $apiKey,
        #[Autowire('%app.instagram_username%')] private string $instagram,
        #[Autowire('%app.telegram_bot_username%')] private string $telegram,
    ) {}

    public function configured(): bool
    {
        return trim((string) $this->apiKey) !== '' && str_starts_with($this->baseUrl, 'https://');
    }

    public function send(string $email, string $segment, string $token, string $subscription): string
    {
        $letter = $this->render($segment, $token, $subscription);
        $message = (new Email())->from($this->notifier->fromAddress())->replyTo($this->support)->to($email)
            ->subject($letter['subject'])->html($letter['html'])->text($letter['txt']);
        $message->getHeaders()
            ->addTextHeader('X-Wearbase-Campaign-Key', NewYearTracking::CODE.'-'.$token)
            ->addTextHeader('List-Unsubscribe', '<'.$letter['unsubscribe'].'>')
            ->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        return (new RusenderApiTransport($this->apiKey, client: $this->client))->send($message)->getMessageId();
    }

    /** @return array{html:string, txt:string, subject:string, unsubscribe:string} */
    public function render(string $segment, ?string $token = null, ?string $subscription = null): array
    {
        $brand = $segment === 'brand';
        $base = rtrim($this->baseUrl, '/');
        $subject = $brand ? 'С Новым 2027 годом! Ваш подарок от WEARBASE 🎄' : 'Пусть в 2027 году всё будет впору! 🎁';
        $unsubscribe = $token ? $base.$this->urls->generate('ny_unsubscribe', compact('token', 'subscription')) : '#preview';
        $links = ['gift' => '#preview', 'instagram' => 'https://www.instagram.com/'.$this->instagram.'/', 'telegram' => 'https://t.me/'.$this->telegram];
        if ($token) {
            foreach (array_keys($links) as $target) {
                $links[$target] = $base.$this->urls->generate('ny_click', compact('token', 'target'));
            }
        }
        $context = compact('brand', 'subject', 'unsubscribe', 'links') + [
            'support_email' => $this->support,
            'handles' => ['instagram' => '@'.$this->instagram, 'telegram' => '@'.$this->telegram],
            'assets' => $token ? $base.self::ASSETS : '',
            'pixel' => $token ? $base.$this->urls->generate('ny_open', compact('token')) : null,
            'preheader' => $brand ? 'Спасибо, что создаёте российскую моду.' : 'Новогодний подарок для вашего гардероба.',
            'paragraphs' => $brand ? [
                'Возможно, прямо сейчас кто-то заворачивает в подарочную бумагу вещь из вашей коллекции.',
                'Спасибо, что создаёте вещи, которые хочется дарить и носить годами.',
                'Желаем вам в новом году смелых коллекций, удачных съёмок и покупателей, которые возвращаются за второй вещью и приводят друзей.',
                'А мы продолжим знакомить людей с российскими брендами.',
            ] : [
                'Желаем вам в новом году чаще находить именно те вещи, которые хочется носить годами.',
                'Пусть в шкафу будет больше любимого, в зеркале — больше поводов улыбнуться, а в жизни — больше счастливых моментов, для которых хочется наряжаться.',
                'Спасибо, что открываете российскую моду вместе с нами.',
            ],
            'gift' => $brand ? 'Персональный разбор карточки' : 'До 10 дополнительных подсказок в день',
            'description' => $brand
                ? 'До 31 января в кабинете вас ждут три совета по вашей карточке. Посмотрите, какие поля стоит заполнить. После подтверждения прав на бренд там же доступна статистика за 28 дней.'
                : 'С 1 по 31 января ИИ-стилист в вашем гардеробе даст до 10 дополнительных подсказок каждый день. Бонус включится автоматически. Общий лимит — до 60 подсказок в день.',
            'cta' => $brand ? 'Получить мой разбор' : 'Открыть мой гардероб',
            'social' => 'В Instagram делимся интересными брендами и идеями для образов. В Telegram отвечаем на ваши вопросы лично.',
            'reason' => $brand ? 'Вы подписались на письма WEARBASE для брендов.' : 'Вы подписались на новости WEARBASE.',
        ];

        // Preview does not initialise storefront globals, which query the currency tables.
        $twig = $token ? $this->twig : new Environment($this->twig->getLoader(), ['strict_variables' => true]);

        return compact('subject', 'unsubscribe') + [
            'html' => $twig->render('emails/ny2027/letter.html.twig', $context),
            'txt' => $twig->render('emails/ny2027/letter.txt.twig', $context),
        ];
    }
}
