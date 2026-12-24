<?php

declare(strict_types=1);

namespace yii2\extensions\user\tests\provider;

use yii2\extensions\user\tests\unit\MailDeliveryTest;

/**
 * Data provider for {@see MailDeliveryTest} test cases.
 */
final class MailDeliveryProvider
{
    /**
     * @phpstan-return array<
     *   string,
     *   array{string, array<string, string>|string|null, list<array<string, string>|string>, string}
     * >
     */
    public static function messages(): array
    {
        $link = "Open this link to continue:\n\nhttps://accounts.example.test/link\n";

        return [
            'sender of the mailer' => [
                'Confirm your email address',
                null,
                [],
                "Confirm your email address. {$link}",
            ],
            'sender address' => [
                'Reset your password',
                'noreply@example.test',
                ['noreply@example.test'],
                "Reset your password. {$link}",
            ],
            'sender address with a name' => [
                'Verify your new email address',
                ['noreply@example.test' => 'Example'],
                [['noreply@example.test' => 'Example']],
                "Verify your new email address. {$link}",
            ],
            'subject outside ASCII' => [
                'Confirme su dirección de correo',
                ['noreply@example.test' => 'Aplicación'],
                [['noreply@example.test' => 'Aplicación']],
                "Confirme su dirección de correo. {$link}",
            ],
        ];
    }
}
