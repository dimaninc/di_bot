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

    public function testTelegramContactButtonCannotBeMixed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Keyboard([[Button::contact('Номер')], [Button::callback('Отмена', 'x')]]))->render(
            Platform::Telegram
        );
    }

    public function testTelegramEditRejectsReplyKeyboard(): void
    {
        $http = new FakeClient([]);
        $api = new TelegramApi(new Config('token'), $http);
        foreach ([new Keyboard([[Button::contact('Номер')]]), Keyboard::removeReply()] as $keyboard) {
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

    public function testInstagramHasNoContactButton(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Keyboard([[Button::contact('Номер')]]))->render(Platform::Instagram);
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
