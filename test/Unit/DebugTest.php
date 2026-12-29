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

use Horde_Smtp_Debug;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(Horde_Smtp_Debug::class, '__construct')]
#[CoversMethod(Horde_Smtp_Debug::class, 'client')]
#[CoversMethod(Horde_Smtp_Debug::class, 'server')]
#[CoversMethod(Horde_Smtp_Debug::class, 'info')]
#[CoversMethod(Horde_Smtp_Debug::class, 'raw')]
class DebugTest extends TestCase
{
    private function createDebugWithStream(): array
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new Horde_Smtp_Debug($stream);

        return [$debug, $stream];
    }

    private function getStreamContents($stream): string
    {
        rewind($stream);
        return stream_get_contents($stream);
    }

    public function testClientWritesWithPrefix(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->client('EHLO localhost');
        $contents = $this->getStreamContents($stream);

        $this->assertStringContainsString('C: EHLO localhost', $contents);
    }

    public function testServerWritesWithPrefix(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->server('250 OK');
        $contents = $this->getStreamContents($stream);

        $this->assertStringContainsString('S: 250 OK', $contents);
    }

    public function testInfoWritesWithPrefix(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->info('Connection established');
        $contents = $this->getStreamContents($stream);

        $this->assertStringContainsString('>> Connection established', $contents);
    }

    public function testRawWritesWithoutPrefix(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->raw('raw data');
        $contents = $this->getStreamContents($stream);

        $this->assertSame('raw data', $contents);
    }

    public function testFirstPrefixedWriteIncludesSessionHeader(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->client('EHLO');
        $contents = $this->getStreamContents($stream);

        $this->assertStringContainsString(str_repeat('-', 30), $contents);
        $this->assertStringContainsString('>> ', $contents);
    }

    public function testInactiveSuppressesOutput(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->active = false;
        $debug->client('EHLO');
        $debug->server('250 OK');
        $debug->info('test');
        $debug->raw('test');
        $contents = $this->getStreamContents($stream);

        $this->assertSame('', $contents);
    }

    public function testClientAppendsNewline(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->client('EHLO');
        $contents = $this->getStreamContents($stream);

        $this->assertStringEndsWith("EHLO\n", $contents);
    }

    public function testClientWithoutEol(): void
    {
        [$debug, $stream] = $this->createDebugWithStream();

        $debug->client('partial', false);
        $contents = $this->getStreamContents($stream);

        $this->assertStringEndsWith('C: partial', $contents);
    }
}
