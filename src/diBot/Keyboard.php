<?php
namespace diBot;

readonly final class Keyboard
{
    /**
     * @param list<list<Button>> $rows
     * @param bool $removeReply Telegram: убрать клавиатуру под полем ввода (после
     *   Button::contact или Button::text); на остальных площадках – пустая клавиатура.
     */
    public function __construct(public array $rows = [], public bool $removeReply = false)
    {
        if ($removeReply && $rows !== []) {
            throw new \InvalidArgumentException('A keyboard removal carries no buttons');
        }
    }

    public static function removeReply(): self
    {
        return new self([], true);
    }

    /** Кнопки, которые Telegram умеет только под полем ввода. */
    private const REPLY_TYPES = ['contact', 'text'];

    private function hasReplyButton(): bool
    {
        foreach ($this->rows as $row) {
            foreach ($row as $button) {
                if ($button instanceof Button && in_array($button->type, self::REPLY_TYPES, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Instagram: рядов нет, кнопки идут списком. До TEMPLATE_BUTTONS_MAX кнопок –
     * ['buttons' => …] для шаблона button (callback – postback, link – web_url); больше –
     * ['quick_replies' => …], только из callback; пустая клавиатура – [].
     */
    public function render(Platform $platform): array
    {
        if ($platform === Platform::Instagram) {
            return $this->instagram();
        }
        if ($platform === Platform::Telegram && $this->removeReply) {
            return ['remove_keyboard' => true];
        }
        if ($platform === Platform::Telegram && $this->hasReplyButton()) {
            return $this->telegramReply();
        }
        $class = match ($platform) {
            Platform::Telegram => Telegram\BotApi::class,
            Platform::Max => Max\BotApi::class,
        };
        $rows = [];
        $total = 0;
        foreach ($this->rows as $row) {
            $rowLimit = $class::BUTTONS_PER_ROW;
            if ($platform === Platform::Max) {
                foreach ($row as $button) {
                    if (
                        $button instanceof Button &&
                        in_array($button->type, ['link', 'contact'], true)
                    ) {
                        $rowLimit = 3;
                    }
                }
            }
            $native = [];
            foreach ($row as $button) {
                $text = self::label($button, $class);
                $native[] = match (true) {
                    $platform === Platform::Telegram => [
                        'text' => $text,
                        $button->type === 'link' ? 'url' : 'callback_data' => $button->value,
                    ],
                    $button->type === 'contact' => ['type' => 'request_contact', 'text' => $text],
                    $button->type === 'text' => ['type' => 'message', 'text' => $text],
                    default => [
                        'type' => $button->type,
                        'text' => $text,
                        $button->type === 'link' ? 'url' : 'payload' => $button->value,
                    ],
                };
                if (++$total > $class::BUTTONS_MAX) {
                    throw new \InvalidArgumentException(
                        'Too many buttons; paginate at the application layer'
                    );
                }
            }
            foreach (array_chunk($native, $rowLimit) as $chunk) {
                $rows[] = $chunk;
            }
        }
        if (count($rows) > $class::ROWS_MAX) {
            throw new \InvalidArgumentException('Too many keyboard rows');
        }
        return $platform === Platform::Telegram
            ? ['inline_keyboard' => $rows]
            : ['type' => 'inline_keyboard', 'payload' => ['buttons' => $rows]];
    }

    /**
     * Клавиатура под полем ввода: кнопки номера и текста в inline нельзя, а callback и ссылка
     * не живут в reply-клавиатуре – смешанную молча не урезаем. Прячется после нажатия; убрать
     * совсем – Keyboard::removeReply() следующим сообщением.
     */
    private function telegramReply(): array
    {
        $class = Telegram\BotApi::class;
        $rows = [];
        $total = 0;
        foreach ($this->rows as $row) {
            $native = [];
            foreach ($row as $button) {
                if (!($button instanceof Button)) {
                    throw new \InvalidArgumentException('Expected Button');
                }
                // Тип – до label(): иначе смешанная клавиатура падала бы на проверке callback.
                if (!in_array($button->type, self::REPLY_TYPES, true)) {
                    throw new \InvalidArgumentException(
                        'Telegram: contact and text buttons cannot share a keyboard with other buttons'
                    );
                }
                $text = self::label($button, $class);
                $native[] =
                    $button->type === 'contact'
                        ? ['text' => $text, 'request_contact' => true]
                        : ['text' => $text];
                if (++$total > $class::BUTTONS_MAX) {
                    throw new \InvalidArgumentException(
                        'Too many buttons; paginate at the application layer'
                    );
                }
            }
            foreach (array_chunk($native, $class::BUTTONS_PER_ROW) as $chunk) {
                $rows[] = $chunk;
            }
        }
        if (count($rows) > $class::ROWS_MAX) {
            throw new \InvalidArgumentException('Too many keyboard rows');
        }
        return ['keyboard' => $rows, 'resize_keyboard' => true, 'one_time_keyboard' => true];
    }

    private function instagram(): array
    {
        $class = Instagram\BotApi::class;
        $buttons = [];
        foreach ($this->rows as $row) {
            foreach ($row as $button) {
                // Тип – до label(): у текстовой кнопки иначе сработала бы проверка подписи.
                if ($button instanceof Button && in_array($button->type, self::REPLY_TYPES, true)) {
                    throw new \InvalidArgumentException('Instagram has no contact or text button');
                }
                $title = self::label($button, $class);
                $buttons[] = [$button, $title];
            }
        }
        if ($buttons === []) {
            return [];
        }
        if (count($buttons) <= $class::TEMPLATE_BUTTONS_MAX) {
            $native = [];
            foreach ($buttons as [$button, $title]) {
                $native[] =
                    $button->type === 'link'
                        ? ['type' => 'web_url', 'url' => $button->value, 'title' => $title]
                        : ['type' => 'postback', 'title' => $title, 'payload' => $button->value];
            }
            return ['buttons' => $native];
        }
        if (count($buttons) > $class::BUTTONS_MAX) {
            throw new \InvalidArgumentException(
                'Too many buttons; paginate at the application layer'
            );
        }
        $native = [];
        foreach ($buttons as [$button, $title]) {
            // Ссылку quick reply не несёт: молча выбросить кнопку нельзя.
            if ($button->type === 'link') {
                throw new \InvalidArgumentException(
                    'Instagram allows link buttons only in keyboards of up to 3 buttons'
                );
            }
            $native[] = ['content_type' => 'text', 'title' => $title, 'payload' => $button->value];
        }
        return ['quick_replies' => $native];
    }

    /** Проверка кнопки и подпись, обрезанная по лимиту площадки. */
    private static function label(mixed $button, string $class): string
    {
        if (!($button instanceof Button)) {
            throw new \InvalidArgumentException('Expected Button');
        }
        if (
            $button->type === 'callback' &&
            (strlen($button->value) < 1 || strlen($button->value) > $class::CALLBACK_MAX_BYTES)
        ) {
            throw new \InvalidArgumentException('Callback payload length is out of range');
        }
        if ($button->type === 'link') {
            Config::assertHttpsUrl($button->value);
            if (strlen($button->value) > 2048) {
                throw new \InvalidArgumentException('Button URL is too long');
            }
        }
        $text = Text::truncate($button->text, $class::BUTTON_TEXT_MAX_UNITS);
        // Подпись текстовой кнопки вернётся боту сообщением – это её payload: не меняем молча.
        if (
            $button->type === 'text' &&
            ($text === '' ||
                $text !== $button->text ||
                // Края – любые пробелы Юникода (NBSP тоже): площадка может их срезать.
                preg_match('~^[\s\p{Z}]|[\s\p{Z}]$~u', $text) === 1)
        ) {
            throw new \InvalidArgumentException('Text button label is empty, padded or too long');
        }
        return $text === '' ? '…' : $text;
    }
}
