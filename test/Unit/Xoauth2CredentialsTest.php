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

use Horde\Smtp\Credentials;
use Horde\Smtp\Xoauth2Credentials;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(Xoauth2Credentials::class, '__construct')]
#[CoversMethod(Xoauth2Credentials::class, 'username')]
#[CoversMethod(Xoauth2Credentials::class, 'accessToken')]
#[CoversMethod(Xoauth2Credentials::class, 'encodedToken')]
class Xoauth2CredentialsTest extends TestCase
{
    public function testImplementsCredentials(): void
    {
        $cred = new Xoauth2Credentials('user@example.com', 'token');

        $this->assertInstanceOf(Credentials::class, $cred);
    }

    public function testUsernameAndToken(): void
    {
        $cred = new Xoauth2Credentials('alice@example.com', 'mytoken');

        $this->assertSame('alice@example.com', $cred->username());
        $this->assertSame('mytoken', $cred->accessToken());
    }

    public function testEncodedTokenMatchesSpec(): void
    {
        $cred = new Xoauth2Credentials(
            'someuser@example.com',
            'vF9dft4qmTc2Nvb3RlckBhdHRhdmlzdGEuY29tCg==',
        );

        $this->assertSame(
            'dXNlcj1zb21ldXNlckBleGFtcGxlLmNvbQFhdXRoPUJlYXJlciB2RjlkZnQ0cW1UYzJOdmIzUmxja0JoZEhSaGRtbHpkR0V1WTI5dENnPT0BAQ==',
            $cred->encodedToken(),
        );
    }

    public function testCallableToken(): void
    {
        $calls = 0;
        $cred = new Xoauth2Credentials('user@example.com', function () use (&$calls): string {
            $calls++;
            return 'token-' . $calls;
        });

        $this->assertSame('token-1', $cred->accessToken());
        $this->assertSame('token-2', $cred->accessToken());
    }
}
