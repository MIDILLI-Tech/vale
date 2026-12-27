<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Mail {
    use PHPUnit\Framework\TestCase;
    use ValeApp\Domain\Mail\ValueObject\MailMessage;
    use ValeApp\Infrastructure\Mail\PhpMailAdapter;
    use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

    final class PhpMailAdapterHeaderInjectionTest extends TestCase
    {
        private DbalSettingsRepository $settings;

        protected function setUp(): void
        {
            $GLOBALS['vl_phpmail_test_calls'] = [];

            $this->settings = $this->createStub(DbalSettingsRepository::class);
            $this->settings->method('get')->willReturnMap([
                ['mail_from_address', 'noreply@example.com', 'noreply@example.com'],
                ['mail_from_name', 'Vale', 'Vale'],
            ]);
        }

        public function testRecipientAndUnsubscribeHeaderCannotInjectLines(): void
        {
            $adapter = new PhpMailAdapter($this->settings);

            $adapter->send(new MailMessage(
                to: "victim@example.com\r\nBcc: attacker@evil.test",
                subject: 'Hello',
                htmlBody: '<p>Hello</p>',
                listUnsubscribeUrl: "https://example.com/unsubscribe\r\nBcc: attacker@evil.test",
            ));

            $calls = $GLOBALS['vl_phpmail_test_calls'];
            self::assertCount(1, $calls);

            $to      = $calls[0]['to'];
            $headers = $calls[0]['headers'];

            self::assertStringNotContainsString("\r", $to);
            self::assertStringNotContainsString("\n", $to);
            self::assertStringContainsString('victim@example.com', $to);
            self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $headers);
            self::assertStringContainsString('List-Unsubscribe: <https://example.com/unsubscribe', $headers);
        }
    }
}

namespace ValeApp\Infrastructure\Mail {
    function mail($to, $subject, $message, $additionalHeaders = '')
    {
        $GLOBALS['vl_phpmail_test_calls'][] = [
            'to'      => $to,
            'subject' => $subject,
            'message' => $message,
            'headers' => $additionalHeaders,
        ];

        return true;
    }
}
