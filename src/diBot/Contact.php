<?php
namespace diBot;

/**
 * Контакт из сообщения собеседника. Персональные данные: в журнал не писать.
 * Чей номер – решает AbstractBotApi::isOwnContact(): карточка бывает чужой.
 */
readonly final class Contact
{
    public function __construct(
        // Как прислала площадка: «+» бывает и нет, приводит к E.164 приложение.
        public string $phone,
        // Аккаунт владельца карточки на площадке; '' – неизвестен.
        public string $userId = '',
        public string $firstName = '',
        public string $lastName = '',
        // MAX: карточка VCF и её подпись hash – по ним проверяется, что номер свой.
        public string $vcf = '',
        public string $hash = ''
    ) {
    }
}
