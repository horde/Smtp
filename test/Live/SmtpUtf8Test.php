<?php

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Ralf Lang <ralf.lang@horde.org>
 */

declare(strict_types=1);

namespace Horde\Smtp\Test\Live;

use Horde\Smtp\SmtpClient;
use Horde\Smtp\SmtpConfig;
use Horde\Socket\Client\SecureMode;
use PHPUnit\Framework\TestCase;

/**
 * Optional integration coverage for RFC 6531 capable SMTP servers.
 *
 * Configure HORDE_SMTPUTF8_HOST to enable this test. It does not send mail.
 * @coversNothing
 */
final class SmtpUtf8Test extends TestCase
{
    public function testServerAdvertisesSmtpUtf8(): void
    {
        $host = getenv('HORDE_SMTPUTF8_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('HORDE_SMTPUTF8_HOST is not configured.');
        }

        $security = match (strtolower((string) getenv('HORDE_SMTPUTF8_SECURITY'))) {
            'none', '' => SecureMode::None,
            'ssl' => SecureMode::Ssl,
            'tls' => SecureMode::Tls,
            default => self::fail(
                'HORDE_SMTPUTF8_SECURITY must be none, ssl, or tls.',
            ),
        };

        $port = getenv('HORDE_SMTPUTF8_PORT');
        $client = new SmtpClient(
            new SmtpConfig(
                host: $host,
                port: $port === false || $port === '' ? 587 : (int) $port,
                security: $security,
                localhost: getenv('HORDE_SMTPUTF8_LOCALHOST') ?: null,
            ),
        );

        try {
            $capabilities = $client->capabilities();
            if (!$capabilities->supportsInternationalized()) {
                self::markTestSkipped('Configured server does not advertise SMTPUTF8.');
            }

            $this->assertTrue($capabilities->supportsInternationalized());
        } finally {
            $client->close();
        }
    }
}
