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

use Horde\Smtp\Debug;
use Horde\Smtp\NullDebug;
use Horde\Smtp\StreamDebug;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

#[CoversMethod(NullDebug::class, 'client')]
#[CoversMethod(NullDebug::class, 'server')]
#[CoversMethod(NullDebug::class, 'info')]
#[CoversMethod(NullDebug::class, 'raw')]
#[CoversMethod(StreamDebug::class, '__construct')]
#[CoversMethod(StreamDebug::class, 'client')]
#[CoversMethod(StreamDebug::class, 'server')]
#[CoversMethod(StreamDebug::class, 'info')]
#[CoversMethod(StreamDebug::class, 'raw')]
class DebugImplTest extends TestCase
{
    public function testNullDebugImplementsInterface(): void
    {
        $debug = new NullDebug();

        $this->assertInstanceOf(Debug::class, $debug);
    }

    public function testNullDebugNoOps(): void
    {
        $debug = new NullDebug();

        $debug->client('test');
        $debug->server('test');
        $debug->info('test');
        $debug->raw('test');

        $this->assertTrue(true);
    }

    public function testStreamDebugImplementsInterface(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $this->assertInstanceOf(Debug::class, $debug);

        fclose($stream);
    }

    public function testStreamDebugClientWritesPrefix(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $debug->client('EHLO localhost');
        rewind($stream);
        $contents = stream_get_contents($stream);

        $this->assertStringContainsString('C: EHLO localhost', $contents);

        fclose($stream);
    }

    public function testStreamDebugServerWritesPrefix(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $debug->server('250 OK');
        rewind($stream);
        $contents = stream_get_contents($stream);

        $this->assertStringContainsString('S: 250 OK', $contents);

        fclose($stream);
    }

    public function testStreamDebugInfoWritesPrefix(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $debug->info('Connected');
        rewind($stream);
        $contents = stream_get_contents($stream);

        $this->assertStringContainsString('>> Connected', $contents);

        fclose($stream);
    }

    public function testStreamDebugRawWritesWithoutPrefix(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $debug->raw('raw data');
        rewind($stream);
        $contents = stream_get_contents($stream);

        $this->assertSame('raw data', $contents);

        fclose($stream);
    }

    public function testStreamDebugFirstPrefixedWriteIncludesHeader(): void
    {
        $stream = fopen('php://memory', 'r+');
        $debug = new StreamDebug($stream);

        $debug->client('EHLO');
        rewind($stream);
        $contents = stream_get_contents($stream);

        $this->assertStringContainsString(str_repeat('-', 30), $contents);

        fclose($stream);
    }
}
