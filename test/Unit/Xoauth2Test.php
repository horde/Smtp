<?php

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Michael Slusarz <slusarz@horde.org>
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */

declare(strict_types=1);

namespace Horde\Smtp\Test\Unit;

use Horde_Smtp_Password_Xoauth2;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;
use Horde_Smtp_Password;

#[CoversMethod(Horde_Smtp_Password_Xoauth2::class, '__construct')]
#[CoversMethod(Horde_Smtp_Password_Xoauth2::class, 'getPassword')]
class Xoauth2Test extends TestCase
{
    public function testTokenGeneration(): void
    {
        $xoauth2 = new Horde_Smtp_Password_Xoauth2(
            'someuser@example.com',
            'vF9dft4qmTc2Nvb3RlckBhdHRhdmlzdGEuY29tCg==',
        );

        $this->assertEquals(
            'dXNlcj1zb21ldXNlckBleGFtcGxlLmNvbQFhdXRoPUJlYXJlciB2RjlkZnQ0cW1UYzJOdmIzUmxja0JoZEhSaGRtbHpkR0V1WTI5dENnPT0BAQ==',
            $xoauth2->getPassword(),
        );
    }

    public function testImplementsPasswordInterface(): void
    {
        $xoauth2 = new Horde_Smtp_Password_Xoauth2('user@example.com', 'token');

        $this->assertInstanceOf(Horde_Smtp_Password::class, $xoauth2);
    }

    public function testUsernameIsAccessible(): void
    {
        $xoauth2 = new Horde_Smtp_Password_Xoauth2('user@example.com', 'token');

        $this->assertSame('user@example.com', $xoauth2->username);
    }

    public function testAccessTokenIsAccessible(): void
    {
        $xoauth2 = new Horde_Smtp_Password_Xoauth2('user@example.com', 'mytoken');

        $this->assertSame('mytoken', $xoauth2->access_token);
    }
}
