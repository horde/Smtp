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

use Horde\Smtp\DefaultSendDataStrategy;
use Horde\Smtp\SendDataStrategy;
use Horde\Smtp\SendEnvelope;
use Horde\Smtp\Strategy;
use Horde\Smtp\TlsSendDataStrategy;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(DefaultSendDataStrategy::class, 'send')]
#[CoversMethod(TlsSendDataStrategy::class, 'send')]
#[CoversMethod(SendEnvelope::class, '__construct')]
class StrategyTest extends TestCase
{
    public function testDefaultSendDataStrategyImplementsInterfaces(): void
    {
        $strategy = new DefaultSendDataStrategy();

        $this->assertInstanceOf(Strategy::class, $strategy);
        $this->assertInstanceOf(SendDataStrategy::class, $strategy);
    }

    public function testTlsSendDataStrategyImplementsInterfaces(): void
    {
        $strategy = new TlsSendDataStrategy();

        $this->assertInstanceOf(Strategy::class, $strategy);
        $this->assertInstanceOf(SendDataStrategy::class, $strategy);
    }

    public function testSendEnvelopeHoldsValues(): void
    {
        $envelope = new SendEnvelope(
            mailCmd: 'MAIL FROM:<from@example.com> SIZE=100',
            recipientCmds: [
                'a@example.com' => 'RCPT TO:<a@example.com>',
                'b@example.com' => 'RCPT TO:<b@example.com>',
            ],
            bodyEncoding: '8bit',
        );

        $this->assertSame('MAIL FROM:<from@example.com> SIZE=100', $envelope->mailCmd);
        $this->assertCount(2, $envelope->recipientCmds);
        $this->assertSame('8bit', $envelope->bodyEncoding);
    }

    public function testSendEnvelopeNullEncoding(): void
    {
        $envelope = new SendEnvelope(
            mailCmd: 'MAIL FROM:<from@example.com>',
            recipientCmds: ['to@example.com' => 'RCPT TO:<to@example.com>'],
            bodyEncoding: null,
        );

        $this->assertNull($envelope->bodyEncoding);
    }
}
