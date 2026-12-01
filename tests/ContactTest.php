<?php
namespace diBot\Tests;
use diBot\{Button, Config, Keyboard, Platform};
use diBot\Max\BotApi as MaxApi;
use diBot\Max\Update as MaxUpdate;
use diBot\Telegram\BotApi as TelegramApi;
use diBot\Telegram\Update as TelegramUpdate;
use PHPUnit\Framework\TestCase;

final class ContactTest extends TestCase
{
    private const VCF = "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:ez-vcard 0.10.3\r\nTEL;TYPE=cell:79990000000\r\nFN:Ivan Ivanov\r\nEND:VCARD\r\n";

    public function testTelegramContactButtonIsReplyKeyboard(): void
    {
        $keyboard = new Keyboard([[Button::contact('Поделиться номером')]]);
        self::assertSame(
            [
                'keyboard' => [[['text' => 'Поделиться номером', 'request_contact' => true]]],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ],
            $keyboard->render(Platform::Telegram)
        );
        self::assertSame(['remove_keyboard' => true], Keyboard::removeReply()->render(Platform::Telegram));
    }

    public function testTextButtonGoesWithContactButton(): void
    {
        $keyboard = new Keyboard([[Button::contact('Номер')], [Button::text('Отмена')]]);
        self::assertSame(
            [[['text' => 'Номер', 'request_contact' => true]], [['text' => 'Отмена']]],
            $keyboard->render(Platform::Telegram)['keyboard']
        );
        self::assertSame(
            [[['type' => 'request_contact', 'text' => 'Номер']], [['type' => 'message', 'text' => 'Отмена']]],
            $keyboard->render(Platform::Max)['payload']['buttons']
        );
    }

    public function testTextButtonLabelIsNeverChanged(): void
    {
        foreach ([Platform::Telegram, Platform::Max] as $platform) {
            foreach ([str_repeat('я', 65), '', ' Отмена', "\u{00A0}Отмена"] as $label) {
                try {
                    (new Keyboard([[Button::text($label)]]))->render($platform);
                    self::fail("Label '{$label}' accepted on {$platform->name}");
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('Text button label', $e->getMessage());
                }
            }
        }
        self::assertSame(
            [['text' => str_repeat('я', 64)]],
            (new Keyboard([[Button::text(str_repeat('я', 64))]]))->render(Platform::Telegram)['keyboard'][0]
        );
    }

    public function testTelegramReplyKeyboardNonButtonIsExpectedButton(): void
    {
        $this->expectExceptionMessage('Expected Button');
        (new Keyboard([[Button::contact('Номер'), 'junk']]))->render(Platform::Telegram);
    }

    public function testTelegramSendsReplyKeyboardInJsonAndMultipart(): void
    {
        $keyboard = new Keyboard([[Button::contact('Номер')], [Button::text('Отмена')]]);
        $path = tempnam(sys_get_temp_dir(), 'di-contact-');
        file_put_contents($path, 'pdf');
        try {
            $ok = fn() => FakeClient::json(['ok' => true, 'result' => ['message_id' => 1]]);
            $http = new FakeClient([$ok(), $ok(), $ok()]);
            $api = new TelegramApi(new Config('token'), $http);
            $api->sendMessage('1', 'Номер?', $keyboard);
            $api->sendFileId('1', 'photo', 'file-id', '', $keyboard);
            $api->sendMedia(
                '1',
                new \diBot\Outgoing\Media('document', 'application/pdf', 3, localPath: $path),
                \diBot\Outgoing\Transport::Upload,
                $keyboard
            );
            $expected = $keyboard->render(Platform::Telegram);
            foreach ([0, 1] as $i) {
                self::assertSame($expected, json_decode($http->requests[$i]->body, true)['reply_markup']);
            }
            self::assertStringEndsWith('/sendDocument', $http->requests[2]->url);
            self::assertStringContainsString(
                json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $http->requests[2]->body
            );
        } finally {
            unlink($path);
        }
    }

    public function testTelegramReplyButtonsCannotBeMixed(): void
    {
        // Пустой payload callback: ошибка – про смешение, а не про длину payload.
        $this->expectExceptionMessage('cannot share a keyboard');
        (new Keyboard([[Button::contact('Номер')], [Button::callback('Отмена', '')]]))->render(
            Platform::Telegram
        );
    }

    public function testTelegramEditRejectsReplyKeyboard(): void
    {
        $http = new FakeClient([]);
        $api = new TelegramApi(new Config('token'), $http);
        $keyboards = [
            new Keyboard([[Button::contact('Номер')]]),
            new Keyboard([[Button::text('Отмена')]]),
            Keyboard::removeReply(),
        ];
        foreach ($keyboards as $keyboard) {
            try {
                $api->editMessage('1', '2', 'text', $keyboard);
                self::fail('Reply keyboard accepted in an edit');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $http->requests);
    }

    public function testMaxContactButtonIsInlineWithThreePerRow(): void
    {
        $row = [Button::contact('Номер'), ...array_fill(0, 3, Button::callback('Да', 'a'))];
        $max = (new Keyboard([$row]))->render(Platform::Max);
        self::assertSame(['type' => 'request_contact', 'text' => 'Номер'], $max['payload']['buttons'][0][0]);
        self::assertCount(3, $max['payload']['buttons'][0]);
        self::assertCount(1, $max['payload']['buttons'][1]);
        self::assertSame([], Keyboard::removeReply()->render(Platform::Max)['payload']['buttons']);
    }

    public function testInstagramHasNoContactOrTextButton(): void
    {
        self::assertSame([], Keyboard::removeReply()->render(Platform::Instagram));
        foreach ([Button::contact('Номер'), Button::text('Отмена')] as $button) {
            try {
                (new Keyboard([[$button]]))->render(Platform::Instagram);
                self::fail("Instagram accepted a {$button->type} button");
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testMaxPhoneFromTelLineOnly(): void
    {
        $phone = fn(string $vcf) => MaxUpdate::fromArray([
            'update_type' => 'message_created',
            'message' => [
                'sender' => ['user_id' => 10],
                'recipient' => ['chat_id' => 5, 'chat_type' => 'dialog'],
                'body' => ['mid' => 'm1', 'attachments' => [['type' => 'contact', 'payload' => ['vcf_info' => $vcf]]]],
            ],
        ])->contact?->phone;
        self::assertSame('+7999', $phone("BEGIN:VCARD\r\nTELEX:123\r\nTEL:+7999\r\nEND:VCARD"));
        self::assertSame('+7-999-000-00-00', $phone("TEL;VALUE=uri;TYPE=cell:tel:+7-999-000-00-00\r\n"));
        self::assertSame('+7999', $phone("BEGIN:VCARD\r\nitem1.TEL:+7999\r\nEND:VCARD"));
        self::assertNull($phone("BEGIN:VCARD\r\nTELEX:123\r\nEND:VCARD"));
        // Пустой TEL – берётся следующий; свёрнутая строка; tel: с параметром; «:» в кавычках.
        self::assertSame('+7999', $phone("TEL;TYPE=home:\r\nTEL;TYPE=cell:+7999\r\n"));
        self::assertSame('+7 999 000', $phone("TEL;TYPE=cell:+7 999\r\n  000\r\nFN:X\r\n"));
        self::assertSame('+7999', $phone("TEL;VALUE=uri:tel:+7999;ext=12\r\n"));
        self::assertSame('+7999', $phone("TEL;X-LABEL=\"a:b\":+7999\r\n"));
    }

    public function testNoContactConfirmationWithoutPlatformSupport(): void
    {
        $update = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 2,
                'from' => ['id' => 10],
                'chat' => ['id' => 10, 'type' => 'private'],
                'contact' => ['phone_number' => '1', 'user_id' => 10],
            ],
        ]);
        $base = new class (new Config('token'), new FakeClient([])) extends \diBot\AbstractBotApi {
            public function platform(): Platform { return Platform::Telegram; }
            public function sendMessage(string $chatId, string $text, ?Keyboard $keyboard = null): array { return []; }
            public function sendMedia(string $chatId, \diBot\Outgoing\Media $media, \diBot\Outgoing\Transport $transport, ?Keyboard $keyboard = null): array { return []; }
            public function sendFileId(string $chatId, string $kind, string $fileId, string $caption = '', ?Keyboard $keyboard = null): array { return []; }
            public function editMessage(string $chatId, string $messageId, string $text, ?Keyboard $keyboard = null, bool $isCaption = false): array { return []; }
            public function answerCallback(string $callbackId, string $notification = ''): array { return []; }
            public function getMe(): array { return []; }
            public function rateLimitDelay(array $response, int $httpStatus = 0): int { return 0; }
            public function downloadAttachment(string $ref, string $url = ''): \diBot\Attachment\Download { throw new \LogicException(); }
            public function setCommands(array $commands): array { return []; }
            public function setWebhook(string $url): array { return []; }
            public function deleteWebhook(?string $url = null): void {}
            public function getUpdates(?string $cursor = null, int $timeout = 25): \diBot\PollBatch { throw new \LogicException(); }
        };
        self::assertFalse($base->isOwnContact($update));
        self::assertFalse(Platform::Instagram->api(new Config('token'))->isOwnContact($update));
    }

    public function testInstagramRejectsTextButtonBeforeLabelCheck(): void
    {
        $this->expectExceptionMessage('Instagram has no contact or text button');
        (new Keyboard([[Button::text(str_repeat('a', 30))]]))->render(Platform::Instagram);
    }

    public function testRemovalCarriesNoButtons(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Keyboard([[Button::callback('x', 'x')]], true);
    }

    public function testTelegramOwnContactOnlyFromSender(): void
    {
        $api = new TelegramApi(new Config('token'), new FakeClient([]));
        $update = fn(array $contact) => TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 2,
                'from' => ['id' => 10, 'first_name' => 'A'],
                'chat' => ['id' => 10, 'type' => 'private'],
                'contact' => $contact,
            ],
        ]);
        $own = $update(['phone_number' => '79990000000', 'first_name' => 'A', 'user_id' => 10]);
        self::assertSame('79990000000', $own->contact->phone);
        self::assertSame(['contact'], $own->otherContent);
        self::assertTrue($api->isOwnContact($own));
        self::assertFalse($api->isOwnContact($update(['phone_number' => '+7999', 'user_id' => 11])));
        // Карточка из телефонной книги без аккаунта Telegram.
        self::assertFalse($api->isOwnContact($update(['phone_number' => '+7999'])));
        self::assertNull($update(['phone_number' => ''])->contact);
        // Подписанный контакт MAX адаптер Telegram не подтверждает.
        $vcf = "TEL;TYPE=cell:79990000000\r\n";
        $max = MaxUpdate::fromArray([
            'update_type' => 'message_created',
            'message' => [
                'sender' => ['user_id' => 10],
                'recipient' => ['chat_id' => 5, 'chat_type' => 'dialog'],
                'body' => [
                    'mid' => 'm1',
                    'attachments' => [[
                        'type' => 'contact',
                        'payload' => ['vcf_info' => $vcf, 'hash' => hash_hmac('sha256', $vcf, 'token'), 'max_info' => ['user_id' => 10]],
                    ]],
                ],
            ],
        ]);
        self::assertFalse($api->isOwnContact($max));
    }

    public function testMaxContactPhoneFromVcfAndHashCheck(): void
    {
        $api = new MaxApi(new Config('token'), new FakeClient([]));
        $update = fn(array $payload, int $sender = 10) => MaxUpdate::fromArray([
            'update_type' => 'message_created',
            'timestamp' => 1,
            'message' => [
                'sender' => ['user_id' => $sender, 'first_name' => 'A'],
                'recipient' => ['chat_id' => 5, 'chat_type' => 'dialog'],
                'body' => ['mid' => 'm1', 'attachments' => [['type' => 'contact', 'payload' => $payload]]],
            ],
        ]);
        $hash = hash_hmac('sha256', self::VCF, 'token');
        $own = $update(['vcf_info' => self::VCF, 'hash' => $hash, 'max_info' => ['user_id' => 10, 'first_name' => 'Ivan']]);
        self::assertSame('79990000000', $own->contact->phone);
        self::assertSame('10', $own->contact->userId);
        self::assertTrue($api->isOwnContact($own));
        self::assertTrue($api->isOwnContact($update(['vcf_info' => self::VCF, 'hash' => strtoupper($hash)])));
        // Отправлено скрепкой – hash нет; подпись другим токеном; карточка другого аккаунта.
        self::assertFalse($api->isOwnContact($update(['vcf_info' => self::VCF])));
        self::assertFalse($api->isOwnContact($update(['vcf_info' => self::VCF, 'hash' => hash_hmac('sha256', self::VCF, 'other')])));
        self::assertFalse($api->isOwnContact($update(['vcf_info' => self::VCF, 'hash' => $hash, 'max_info' => ['user_id' => 11]])));
        self::assertNull($update(['vcf_info' => "BEGIN:VCARD\r\nFN:X\r\nEND:VCARD"])->contact);
        // Контакт Telegram адаптер MAX не подтверждает.
        $telegram = TelegramUpdate::fromArray([
            'update_id' => 1,
            'message' => [
                'message_id' => 2,
                'from' => ['id' => 10],
                'chat' => ['id' => 10, 'type' => 'private'],
                'contact' => ['phone_number' => '1', 'user_id' => 10],
            ],
        ]);
        self::assertFalse($api->isOwnContact($telegram));
    }
}
