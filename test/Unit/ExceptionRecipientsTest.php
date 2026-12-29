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

use Horde_Smtp_Exception;
use Horde_Smtp_Exception_Recipients;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(Horde_Smtp_Exception_Recipients::class, '__construct')]
#[CoversMethod(Horde_Smtp_Exception_Recipients::class, '__get')]
class ExceptionRecipientsTest extends TestCase
{
    public function testExtendsSmtpException(): void
    {
        $e = new Horde_Smtp_Exception_Recipients('error');

        $this->assertInstanceOf(Horde_Smtp_Exception::class, $e);
    }

    public function testDefaultRecipientsIsEmptyArray(): void
    {
        $e = new Horde_Smtp_Exception_Recipients('error');

        $this->assertSame([], $e->recipients);
    }

    public function testRecipientsCanBeSet(): void
    {
        $e = new Horde_Smtp_Exception_Recipients('error');
        $e->recipients = ['bad@example.com', 'worse@example.com'];

        $this->assertSame(
            ['bad@example.com', 'worse@example.com'],
            $e->recipients,
        );
    }
}
