<?php

declare(strict_types=1);

namespace App\Service\Support;

/**
 * Домен email-адреса (lowercase, часть после @). Общий атом для сравнений
 * email↔email (BrandClaimController::checkEmailDomain) и email↔сайт
 * (App\Service\Moderation\ApplicationMatcher) — не дублируем парсинг.
 */
final class EmailDomain
{
    /** Free-провайдеры — у мелких брендов норма, домен бренда с ними не сравниваем. */
    public const FREE_EMAIL_PROVIDERS = [
        'gmail.com', 'yandex.ru', 'ya.ru', 'yandex.com', 'mail.ru', 'bk.ru', 'list.ru',
        'inbox.ru', 'internet.ru', 'rambler.ru', 'icloud.com', 'me.com', 'outlook.com',
        'hotmail.com', 'proton.me', 'protonmail.com',
    ];

    public static function ofEmail(string $email): string
    {
        $parts = explode('@', trim($email));

        return strtolower(trim($parts[1] ?? ''));
    }
}
