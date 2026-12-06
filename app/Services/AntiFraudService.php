<?php

namespace App\Services;

class AntiFraudService
{
    /**
     * Common Cyrillic/Latin lookalikes. Normalizing both the text and the
     * dictionary entries lets us catch simple homoglyph obfuscation.
     */
    private const HOMOGLYPHS = [
        'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c',
        'у' => 'y', 'х' => 'x', 'к' => 'k', 'м' => 'm', 'т' => 't',
        'в' => 'b', 'н' => 'h',
    ];

    private static array $stopPatterns = [
        'danger' => [
            'код из смс' => 'Запрос одноразового СМС-пароля. Настоящие сотрудники банков НИКОГДА его не спрашивают!',
            'код из sms' => 'Запрос одноразового СМС-пароля. Настоящие сотрудники банков НИКОГДА его не спрашивают!',
            'смс код' => 'Запрос одноразового СМС-пароля. Настоящие сотрудники банков НИКОГДА его не спрашивают!',
            'смс-код' => 'Запрос одноразового СМС-пароля. Настоящие сотрудники банков НИКОГДА его не спрашивают!',
            'sms код' => 'Запрос одноразового СМС-пароля. Настоящие сотрудники банков НИКОГДА его не спрашивают!',
            'код подтверждения' => 'Запрос проверочного кода. Никому не сообщайте коды из сообщений!',
            'три цифры' => 'Запрос CVV/CVC кода с обратной стороны карты. Это конфиденциальные данные для списания средств!',
            'cvv' => 'Попытка узнать защитный код банковской карты.',
            'номер карты' => 'Запрос полных реквизитов платёжной карты.',
            'безопасный счет' => 'Классическая фраза мошенников: «переведите деньги на безопасный счёт». Таких счетов не существует!',
            'безопасный счёт' => 'Классическая фраза мошенников: «переведите деньги на безопасный счёт». Таких счетов не существует!',
            'следственный комитет' => 'Запугивание проверками и уголовными делами. Спецслужбы не звонят гражданам в мессенджерах!',
            'депозит под высокий' => 'Финансовая пирамида или мошенническая схема.'
        ],
        'warning' => [
            'viber' => 'Звонок якобы от банка через Вайбер. Официальные банки никогда не звонят через Viber!',
            'вайбер' => 'Звонок якобы от банка через Вайбер. Официальные банки никогда не звонят через Viber!',
            'telegram' => 'Звонок или сообщение в мессенджере с логотипом банка или госорганов.',
            'телеграм' => 'Звонок или сообщение в мессенджере с логотипом банка или госорганов.',
            'проверка счетчик' => 'Навязывание сомнительных платных услуг по замене или поверке приборов.',
            'проверка счётчик' => 'Навязывание сомнительных платных услуг по замене или поверке приборов.',
            'срочно переведите' => 'Искусственное создание паники, спешки и эмоционального давления.'
        ]
    ];

    /**
     * Normalize text for matching: lowercase, unify ё/е, drop zero-width and
     * soft-hyphen characters, map common homoglyphs, and collapse punctuation.
     */
    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace(['ё', 'Ё'], ['е', 'е'], $text);
        $text = str_replace(
            ["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\u{00AD}"],
            '',
            $text
        );
        $text = strtr($text, self::HOMOGLYPHS);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /**
     * A punctuation/space-free view catches "к о д", "к-о-д" and similar
     * splitting tricks while still matching the same dictionary phrases.
     */
    private static function compact(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? $text;
    }

    private static function contains(string $normalized, string $compact, string $keyword): bool
    {
        $normalizedKeyword = self::normalize($keyword);
        if ($normalizedKeyword === '') {
            return false;
        }
        if (mb_strpos($normalized, $normalizedKeyword) !== false) {
            return true;
        }

        $compactKeyword = self::compact($normalizedKeyword);
        return $compactKeyword !== '' && mb_strpos($compact, $compactKeyword) !== false;
    }

    public static function analyze(string $text): array
    {
        $normalized = self::normalize($text);
        $compact = self::compact($normalized);
        $foundDangers = [];
        $foundWarnings = [];

        foreach (self::$stopPatterns['danger'] as $keyword => $advice) {
            if (self::contains($normalized, $compact, $keyword)) {
                $foundDangers[] = [
                    'pattern' => $keyword,
                    'advice' => $advice
                ];
            }
        }

        foreach (self::$stopPatterns['warning'] as $keyword => $advice) {
            if (self::contains($normalized, $compact, $keyword)) {
                $foundWarnings[] = [
                    'pattern' => $keyword,
                    'advice' => $advice
                ];
            }
        }

        $riskLevel = 'safe';
        $summary = 'Подозрительных признаков мошенничества не обнаружено. Однако всегда сохраняйте бдительность!';

        if (!empty($foundDangers)) {
            $riskLevel = 'danger';
            $summary = 'ВНИМАНИЕ! Обнаружены признаки опасного мошенничества! Немедленно положите трубку и ни в коем случае не передавайте данные!';
        } elseif (!empty($foundWarnings)) {
            $riskLevel = 'warning';
            $summary = 'Будьте осторожны! В сообщении обнаружены подозрительные фразы. Перепроверьте информацию в официальном банке или соцслужбе.';
        }

        return [
            'risk_level' => $riskLevel,
            'summary' => $summary,
            'danger_matches' => $foundDangers,
            'warning_matches' => $foundWarnings
        ];
    }
}
