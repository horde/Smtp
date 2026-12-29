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

use Horde\Smtp\SendResult;
use Horde\Smtp\SmtpException;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(SendResult::class, '__construct')]
#[CoversMethod(SendResult::class, 'allSuccessful')]
#[CoversMethod(SendResult::class, 'successful')]
#[CoversMethod(SendResult::class, 'failed')]
class SendResultTest extends TestCase
{
    public function testAllSuccessful(): void
    {
        $result = new SendResult([
            'a@example.com' => true,
            'b@example.com' => true,
        ]);

        $this->assertTrue($result->allSuccessful());
    }

    public function testNotAllSuccessful(): void
    {
        $result = new SendResult([
            'a@example.com' => true,
            'b@example.com' => new SmtpException('rejected', smtpCode: 550),
        ]);

        $this->assertFalse($result->allSuccessful());
    }

    public function testSuccessfulReturnsAddresses(): void
    {
        $result = new SendResult([
            'a@example.com' => true,
            'b@example.com' => new SmtpException('rejected'),
            'c@example.com' => true,
        ]);

        $this->assertSame(['a@example.com', 'c@example.com'], $result->successful());
    }

    public function testFailedReturnsExceptions(): void
    {
        $ex = new SmtpException('rejected', smtpCode: 550);
        $result = new SendResult([
            'a@example.com' => true,
            'b@example.com' => $ex,
        ]);

        $failed = $result->failed();
        $this->assertCount(1, $failed);
        $this->assertSame($ex, $failed['b@example.com']);
    }

    public function testEmptyRecipients(): void
    {
        $result = new SendResult([]);
        $this->assertTrue($result->allSuccessful());
        $this->assertSame([], $result->successful());
        $this->assertSame([], $result->failed());
    }
}
