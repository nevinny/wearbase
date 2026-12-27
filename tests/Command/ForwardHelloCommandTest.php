<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ForwardHelloCommand;
use App\Mailer\RusenderApiTransport;
use App\Notification\EmailNotifier;
use App\Notification\TelegramNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Mailer;

final class ForwardHelloCommandTest extends TestCase
{
    private string $dir;
    private CommandTester $tester;
    private array $mail = [];
    private array $alerts = [];
    private bool $failMail = false;
    private bool $failTelegram = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/wb-inbox-'.bin2hex(random_bytes(8)).'/.maildir';
        (new Filesystem())->mkdir([$this->dir.'/cur', $this->dir.'/new'], 0700);
        $emailClient = new MockHttpClient(function ($method, $url, $options) {
            $this->mail[] = json_decode($options['body'], true);
            return new MockResponse('{}', ['http_code' => $this->failMail ? 503 : 201]);
        });
        $telegramClient = new MockHttpClient(function ($method, $url, $options) {
            $this->alerts[] = json_decode($options['body'], true);
            return new MockResponse($this->failTelegram ? '{"ok":false}' : '{"ok":true,"result":{"message_id":42}}');
        });
        $mailer = new Mailer(new RusenderApiTransport('test', client: $emailClient));
        $this->tester = new CommandTester(new ForwardHelloCommand(
            new EmailNotifier($mailer, 'admin@example.org', new NullLogger(), 'hello@example.org'),
            $mailer, new TelegramNotifier($telegramClient, 'test', new NullLogger()), 'admin',
        ));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(dirname($this->dir));
    }

    private function runInbox(array $options = []): int
    {
        return $this->tester->execute(['maildir' => $this->dir] + $options);
    }

    public function testHistoryDryRunConcurrentWorkerAndIndependentTelegramRetry(): void
    {
        $raw = "From: Jane <owner@example.org>\r\nSubject: =?UTF-8?B?".base64_encode('Вопрос <b>')."?=\r\n"
            ."Content-Type: multipart/mixed; boundary=MixedCase\r\n\r\n--MixedCase\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .base64_encode('Приватное сообщение')."\r\n--MixedCase--\r\n";
        file_put_contents($this->dir.'/cur/old:2,S', $raw);
        file_put_contents($this->dir.'/new/first', $raw);
        self::assertSame(0, $this->runInbox(['--init' => true]));
        self::assertSame(0, $this->runInbox(['--dry-run' => true]));
        $lock = fopen($this->dir, 'r');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        self::assertSame(1, $this->runInbox());
        fclose($lock);
        self::assertSame([], $this->mail);
        self::assertSame([], $this->alerts);

        $this->failTelegram = true;
        self::assertSame(1, $this->runInbox());
        rename($this->dir.'/new/first', $this->dir.'/cur/first:2,S');
        $this->failTelegram = false;
        self::assertSame(0, $this->runInbox());
        self::assertSame(0, $this->runInbox());
        self::assertCount(1, $this->mail);
        self::assertCount(2, $this->alerts);
        self::assertSame('admin@example.org', $this->mail[0]['mail']['to']['email']);
        self::assertSame(['Reply-To' => 'owner@example.org'], $this->mail[0]['mail']['headers']);
        self::assertStringContainsString('Приватное сообщение', $this->mail[0]['mail']['text']);
        self::assertStringContainsString('Вопрос &lt;b&gt;', $this->alerts[0]['text']);
        self::assertStringNotContainsString('Приватное сообщение', $this->alerts[0]['text']);
    }

    public function testReadBeforeFirstRunAndIndependentMailRetry(): void
    {
        $this->runInbox(['--init' => true]);
        file_put_contents($this->dir.'/cur/mail:2,S', "From: user@example.org\nSubject: Question\n\nBody");
        $this->failMail = true;
        self::assertSame(1, $this->runInbox());
        $this->failMail = false;
        self::assertSame(0, $this->runInbox());
        self::assertSame(0, $this->runInbox());
        self::assertCount(2, $this->mail);
        self::assertCount(1, $this->alerts);
        self::assertNotEmpty($this->mail[0]['idempotencyKey']);
        self::assertSame($this->mail[0]['idempotencyKey'], $this->mail[1]['idempotencyKey']);
    }

    public function testNoLoopsAndNoAlertsForAutomatedMail(): void
    {
        $this->runInbox(['--init' => true]);
        foreach ([
            'From: HELLO@example.org', 'From: Mailer-Daemon@example.org',
            "From: person@example.org\nAuto-Submitted: auto-replied",
            "From: person@example.org\nReturn-Path: <>",
            "From: person@example.org\nContent-Type: multipart/report; boundary=abc",
            'From: no-reply@example.org', "From: news@example.org\nList-Unsubscribe: <mailto:stop@example.org>",
        ] as $i => $header) {
            file_put_contents($this->dir.'/new/'.$i, $header."\nSubject: Test\n\nBody");
        }
        self::assertSame(0, $this->runInbox());
        self::assertSame(0, $this->runInbox());
        self::assertCount(2, $this->mail);
        self::assertSame([], $this->alerts);
    }
}
