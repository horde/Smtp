<?php

/**
 * Copyright 2025-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */

declare(strict_types=1);

namespace Horde\Smtp\Test\Unit;

use Horde\Smtp\MailboxValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MailboxValidator::class)]
class MailboxValidatorTest extends TestCase
{
    #[DataProvider('validAddresses')]
    public function testValidAddresses(string $address): void
    {
        $this->assertTrue(MailboxValidator::isValid($address));
    }

    public static function validAddresses(): array
    {
        return [
            ['from@example.com'],
            [str_repeat('a', 64) . '@example.com'],
            ['user+tag@example.co.uk'],
            ['"quoted local"@example.com'],
            ['"a\"b"@example.com'],
            ['δοκιμή@παράδειγμα.ελ'],
            ['用户@例子.公司'],
            ['δοκιμή@xn--hxajbheg2az3al.xn--qxam'],
            ['local@[192.0.2.1]'],
            ['local@[IPv6:2001:db8::1]'],
        ];
    }

    #[DataProvider('invalidAddresses')]
    public function testInvalidAddresses(string $address): void
    {
        $this->assertFalse(MailboxValidator::isValid($address));
    }

    public static function invalidAddresses(): array
    {
        return [
            [''],
            [str_repeat('a', 65) . '@example.com'],
            ['missing-at.example.com'],
            ['two@@example.com'],
            ['.leading@example.com'],
            ['trailing.@example.com'],
            ['two..dots@example.com'],
            ['has space@example.com'],
            ['"unterminated@example.com'],
            ['"unescaped"quote@example.com'],
            ['user@'],
            ['user@example..com'],
            ['user@-example.com'],
            ['user@example-.com'],
            ["user@exa\u{00A0}mple.com"],
            ['user@xn--.com'],
            ['user@[not-an-ip]'],
            ["user@example.com\r\nX-Injected: yes"],
            ["user\x80@example.com"],
        ];
    }
}
