<?php

/**
 * SMTP client regression and RFC 6531/6532/6533 integration tests.
 *
 * Test case wire expectations are based on RFC 3461 Appendix A, RFC 3464 Appendix E,
 * RFC 6533 §§4.2, 4.4, and 4.5, RFC 2033 §4.2, RFC 3030 §4.1 and the
 * Postfix DSN instructions.
 *
 * @see https://www.rfc-editor.org/rfc/rfc6533
 * @see https://www.rfc-editor.org/rfc/rfc2033#section-4.2
 * @see https://www.rfc-editor.org/rfc/rfc3030#section-4.1
 * @see https://www.postfix.org/DSN_README.html
 */

declare(strict_types=1);

namespace Horde\Smtp\Test\Unit;

use Horde\Mime\Dsn\DsnAddress;
use Horde\Mime\Dsn\DsnNotifyOption;
use Horde\Mime\Dsn\DsnOptions;
use Horde\Mime\Dsn\DsnReturnMode;
use Horde\Mime\Dsn\DsnPerMessageFields;
use Horde\Mime\Dsn\DsnPerRecipientFields;
use Horde\Mime\Dsn\GlobalDeliveryStatus;
use Horde\Mime\Dsn\GlobalDeliveryStatusBuilder;
use Horde\Mime\Dsn\SmtpRecipientResult;
use Horde\Mime\MdnReport;
use Horde\Mime\MimeParserConfig;
use Horde\Smtp\AuthenticationException;
use Horde\Smtp\ConnectionException;
use Horde\Smtp\DefaultSendDataStrategy;
use Horde\Smtp\NullDebug;
use Horde\Smtp\PasswordCredentials;
use Horde\Smtp\PlainAuthenticator;
use Horde\Smtp\Protocol;
use Horde\Smtp\RecipientsException;
use Horde\Smtp\SendResult;
use Horde\Smtp\ServerCapabilities;
use Horde\Smtp\SmtpClient;
use Horde\Smtp\SmtpConfig;
use Horde\Smtp\SmtpException;
use Horde\Smtp\SmtpResponse;
use Horde\Smtp\TlsSendDataStrategy;
use Horde\Smtp\Test\FakeSmtpConnection;
use Horde\Smtp\Xoauth2Authenticator;
use Horde\Smtp\Xoauth2Credentials;
use Horde\Socket\Client\SecureMode;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

#[CoversMethod(SmtpClient::class, '__construct')]
#[CoversMethod(SmtpClient::class, 'connect')]
#[CoversMethod(SmtpClient::class, 'send')]
#[CoversMethod(SmtpClient::class, 'verify')]
#[CoversMethod(SmtpClient::class, 'expand')]
#[CoversMethod(SmtpClient::class, 'capabilities')]
#[CoversMethod(SmtpClient::class, 'noop')]
#[CoversMethod(SmtpClient::class, 'reset')]
#[CoversMethod(SmtpClient::class, 'processQueue')]
#[CoversMethod(SmtpClient::class, 'close')]
class SmtpClientTest extends TestCase
{
    private function makeConnection(array $ehloLines = [], int $greeting = 220): FakeSmtpConnection
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse($greeting, ['ESMTP ready']));
        $conn->queueResponse(new SmtpResponse(250, $ehloLines));
        return $conn;
    }

    private function defaultEhloLines(): array
    {
        return [
            'mail.example.com',
            'SIZE 10240000',
            'PIPELINING',
            '8BITMIME',
            'AUTH PLAIN LOGIN',
        ];
    }

    public function testConstructorValidatesPort(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SmtpClient(
            new SmtpConfig(port: 25, security: SecureMode::None),
            Protocol::Lmtp,
        );
    }

    public function testConnectSendsEhloAndReturnsCapabilities(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $caps = $client->connect();

        $this->assertInstanceOf(ServerCapabilities::class, $caps);
        $this->assertTrue($caps->supportsPipelining());
        $this->assertTrue($caps->supports8BitMime());
        $this->assertSame('EHLO', substr($conn->written[0], 0, 4));
    }

    public function testConnectConvertsUnicodeLocalhostToAscii(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                localhost: '例子.公司',
            ),
            connection: $conn,
        );

        $client->connect();

        $this->assertSame('EHLO xn--fsqu00a.xn--55qx5d', $conn->written[0]);
    }

    public function testConnectRejectsInvalidUnicodeLocalhost(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                localhost: 'bad..example',
            ),
            connection: $conn,
        );

        $this->expectException(InvalidArgumentException::class);
        $client->connect();
    }

    public function testConnectLmtpSendsLhlo(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'lmtp.local',
            'ENHANCEDSTATUSCODES',
            'PIPELINING',
        ]));

        $client = new SmtpClient(
            new SmtpConfig(port: 24, security: SecureMode::None),
            Protocol::Lmtp,
            connection: $conn,
        );

        $client->connect();

        $this->assertStringStartsWith('LHLO', $conn->written[0]);
    }

    public function testConnectIsIdempotent(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $caps1 = $client->connect();
        $caps2 = $client->connect();

        $this->assertSame($caps1, $caps2);
    }

    public function testConnectAuthenticatesWhenCredentialsProvided(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, $this->defaultEhloLines()));
        $conn->queueResponse(new SmtpResponse(235, ['Authenticated']));

        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                credentials: new PasswordCredentials('user', 'pass'),
            ),
            authenticators: [new PlainAuthenticator()],
            connection: $conn,
        );

        $client->connect();

        $hasAuth = false;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'AUTH PLAIN')) {
                $hasAuth = true;
                break;
            }
        }
        $this->assertTrue($hasAuth);
    }

    public function testConnectThrowsWhenNoAuthAdvertised(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'mail.example.com',
            'SIZE 10240000',
        ]));

        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                credentials: new Xoauth2Credentials('user', 'token'),
            ),
            authenticators: [new Xoauth2Authenticator()],
            connection: $conn,
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('does not advertise AUTH');
        $client->connect();
    }

    public function testConnectWithXoauth2Authenticates(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'mail.example.com',
            'AUTH XOAUTH2',
        ]));
        $conn->queueResponse(new SmtpResponse(235));

        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                credentials: new Xoauth2Credentials('user@example.com', 'ya29.tok'),
            ),
            authenticators: [new Xoauth2Authenticator()],
            connection: $conn,
        );

        $client->connect();

        $hasAuth = false;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'AUTH XOAUTH2')) {
                $hasAuth = true;
                break;
            }
        }
        $this->assertTrue($hasAuth);
    }

    public function testNoop(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->noop();

        $this->assertSame('NOOP', $conn->written[1]);
    }

    public function testReset(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->reset();

        $this->assertSame('RSET', $conn->written[1]);
    }

    public function testVerifyUsesSmtputf8ParameterAndAcceptsUtf8Reply(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250, ['δοκιμή@παράδειγμα.ελ']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $response = $client->verify('δοκιμή@παράδειγμα.ελ');

        $this->assertSame(250, $response->code);
        $this->assertSame(['δοκιμή@παράδειγμα.ελ'], $response->lines);
        $this->assertSame('VRFY δοκιμή@παράδειγμα.ελ SMTPUTF8', $conn->written[1]);
    }

    public function testVerifyReturnsUtf8MailboxFor550Response(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8 unexpected-parameter',
        ]);
        $conn->queueResponse(new SmtpResponse(550, ['δοκιμή@παράδειγμα.ελ']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $response = $client->verify('δοκιμή@παράδειγμα.ελ');

        $this->assertSame(550, $response->code);
        $this->assertSame(['δοκιμή@παράδειγμα.ελ'], $response->lines);
        $this->assertSame('VRFY δοκιμή@παράδειγμα.ελ SMTPUTF8', $conn->written[1]);
    }

    public function testExpandUsesSmtputf8Parameter(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(252, ['Cannot expand']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $response = $client->expand('グループ');

        $this->assertSame(252, $response->code);
        $this->assertSame('EXPN グループ SMTPUTF8', $conn->written[1]);
    }

    public function testExpandReturnsUtf8ReplyFor250Response(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250, ['名前 <ユーザー@例子.公司>']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $response = $client->expand('グループ');

        $this->assertSame(250, $response->code);
        $this->assertSame(['名前 <ユーザー@例子.公司>'], $response->lines);
    }

    public function testVerifyDoesNotUseSmtputf8ForAsciiQuery(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250, ['User <user@example.com>']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->verify('user@example.com');

        $this->assertSame('VRFY user@example.com', $conn->written[1]);
    }

    public function testVerifyDoesNotUseSmtputf8ForAsciiQueryWhenAdvertised(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250, ['User <user@example.com>']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->verify('user@example.com');

        $this->assertSame('VRFY user@example.com', $conn->written[1]);
    }

    public function testVerifyUsesSmtputf8WithLmtpGreeting(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'lmtp.local',
            'ENHANCEDSTATUSCODES',
            'PIPELINING',
            '8BITMIME',
            'SMTPUTF8',
        ]));
        $conn->queueResponse(new SmtpResponse(250, ['δοκιμή@παράδειγμα.ελ']));

        $client = new SmtpClient(
            new SmtpConfig(
                port: 24,
                security: SecureMode::None,
                localhost: 'localhost',
            ),
            Protocol::Lmtp,
            connection: $conn,
        );

        $client->verify('δοκιμή@παράδειγμα.ελ');

        $this->assertSame('LHLO localhost', $conn->written[0]);
        $this->assertSame('VRFY δοκιμή@παράδειγμα.ελ SMTPUTF8', $conn->written[1]);
    }

    public function testVerifyRejectsInternationalizedQueryWithoutSmtputf8(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('SMTPUTF8');
        $client->verify('δοκιμή@παράδειγμα.ελ');
    }

    public function testClose(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(221));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->connect();
        $client->close();

        $this->assertSame('QUIT', $conn->written[1]);
    }

    public function testCloseBeforeConnectIsNoop(): void
    {
        $conn = new FakeSmtpConnection();
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->close();

        $this->assertSame([], $conn->written);
    }

    public function testSendSmtp(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $result = $client->send('from@example.com', 'to@example.com', "Subject: Test\r\n\r\nHello");

        $this->assertInstanceOf(SendResult::class, $result);
        $this->assertTrue($result->allSuccessful());
        $this->assertSame(['to@example.com'], $result->successful());

        $hasMailFrom = false;
        $hasRcptTo = false;
        $hasData = false;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'MAIL FROM:<from@example.com>')) {
                $hasMailFrom = true;
            }
            if ($line === 'RCPT TO:<to@example.com>') {
                $hasRcptTo = true;
            }
            if ($line === 'DATA') {
                $hasData = true;
            }
        }
        $this->assertTrue($hasMailFrom);
        $this->assertTrue($hasRcptTo);
        $this->assertTrue($hasData);
    }

    public function testSmtpPipelinedRecipientFailurePreservesReplyDetails(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'PIPELINING',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(
            553,
            ['Adresse nicht zulässig'],
            '5.6.7',
        ));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                'tö@example.com',
                "Subject: Test\r\n\r\nBody",
            );
            self::fail('Expected RecipientsException');
        } catch (RecipientsException $e) {
            $this->assertSame(553, $e->smtpCode);
            $this->assertSame('5.6.7', $e->enhancedCode);
            $this->assertSame('Recipient(s) rejected', $e->getMessage());
            $this->assertSame(['tö@example.com'], $e->recipients);
            $this->assertSame(
                'Adresse nicht zulässig',
                $e->failures['tö@example.com']->getMessage(),
            );
        }
    }

    public function testSmtpSequentialRecipientFailurePreservesReplyDetails(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(
            553,
            ['Adresse nicht zulässig'],
            '5.6.7',
        ));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                'tö@example.com',
                "Subject: Test\r\n\r\nBody",
            );
            self::fail('Expected RecipientsException');
        } catch (RecipientsException $e) {
            $this->assertSame(553, $e->smtpCode);
            $this->assertSame('5.6.7', $e->enhancedCode);
            $this->assertSame(['tö@example.com'], $e->recipients);
            $this->assertSame(
                'Adresse nicht zulässig',
                $e->failures['tö@example.com']->getMessage(),
            );
        }
    }

    public function testSmtpSenderFailurePreservesUtf8ReplyDetails(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(
            550,
            ['Absenderadresse nicht zulässig'],
            '5.6.7',
        ));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'tö@example.com',
                'to@example.com',
                "Subject: Test\r\n\r\nBody",
            );
            self::fail('Expected SmtpException');
        } catch (SmtpException $e) {
            $this->assertSame(550, $e->smtpCode);
            $this->assertSame('5.6.7', $e->enhancedCode);
            $this->assertSame('Absenderadresse nicht zulässig', $e->getMessage());
        }
    }

    public function testSmtpPostDataFailurePreservesUtf8ReplyDetails(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(
            554,
            ['Nachricht enthält nicht unterstützte UTF-8-Header'],
            '5.6.9',
        ));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                'to@example.com',
                "Subject: Test\r\n\r\nBody",
            );
            self::fail('Expected SmtpException');
        } catch (SmtpException $e) {
            $this->assertSame(554, $e->smtpCode);
            $this->assertSame('5.6.9', $e->enhancedCode);
            $this->assertSame(
                'Nachricht enthält nicht unterstützte UTF-8-Header',
                $e->getMessage(),
            );
        }
    }

    public function testSendRejectsInvalidSenderBeforeConnecting(): void
    {
        $conn = new FakeSmtpConnection();
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(InvalidArgumentException::class);
        $client->send('invalid sender@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");
    }

    public function testSendRejectsInvalidRecipientBeforeConnecting(): void
    {
        $conn = new FakeSmtpConnection();
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(InvalidArgumentException::class);
        $client->send('from@example.com', 'invalid recipient@example.com', "Subject: Test\r\n\r\nBody");
    }

    public function testSendLmtpPerRecipient(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'lmtp.local',
            'ENHANCEDSTATUSCODES',
            'PIPELINING',
        ]));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(550, ['User unknown'], '5.1.1'));

        $client = new SmtpClient(
            new SmtpConfig(port: 24, security: SecureMode::None),
            Protocol::Lmtp,
            connection: $conn,
        );

        $result = $client->send(
            'from@example.com',
            ['a@example.com', 'b@example.com'],
            "Subject: Test\r\n\r\nHello",
        );

        $this->assertFalse($result->allSuccessful());
        $this->assertSame(['a@example.com'], $result->successful());
        $this->assertArrayHasKey('b@example.com', $result->failed());
        $recipientResults = $result->recipientResults();
        $this->assertSame([250, 550], array_map(
            static fn (SmtpRecipientResult $item): int => $item->smtpCode,
            $recipientResults,
        ));
        $this->assertSame('2.0.0', $recipientResults[0]->enhancedStatus);
        $this->assertSame('5.1.1', $recipientResults[1]->enhancedStatus);
        $report = $client->buildDeliveryStatusReport($result, 'lmtp.local');
        $this->assertSame('lmtp.local', $report->perMessage->reportingMta);
        $this->assertSame('delivered', $report->recipients[0]->action);
        $this->assertSame('failed', $report->recipients[1]->action);
    }

    public function testLmtpAllRecipientFailuresPreserveReplyDetails(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'lmtp.local',
            'ENHANCEDSTATUSCODES',
            'PIPELINING',
        ]));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(
            553,
            ['Empfängeradresse nicht zulässig'],
            '5.6.7',
        ));
        $conn->queueResponse(new SmtpResponse(
            554,
            ['Zustellung fehlgeschlagen'],
            '5.6.9',
        ));

        $client = new SmtpClient(
            new SmtpConfig(port: 24, security: SecureMode::None),
            Protocol::Lmtp,
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                ['a@example.com', 'b@example.com'],
                "Subject: Test\r\n\r\nBody",
            );
            self::fail('Expected RecipientsException');
        } catch (RecipientsException $e) {
            $this->assertSame(553, $e->smtpCode);
            $this->assertSame('5.6.7', $e->enhancedCode);
            $this->assertSame(
                ['a@example.com', 'b@example.com'],
                $e->recipients,
            );
            $this->assertSame(
                'Zustellung fehlgeschlagen',
                $e->failures['b@example.com']->getMessage(),
            );
        }
    }

    public function testLmtpRequiresEnhancedStatusCodes(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, ['lmtp.local', 'PIPELINING']));

        $client = new SmtpClient(
            new SmtpConfig(port: 24, security: SecureMode::None),
            Protocol::Lmtp,
            connection: $conn,
        );

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('ENHANCEDSTATUSCODES');
        $client->connect();
    }

    public function testDefaultAuthenticatorsForPassword(): void
    {
        $conn = new FakeSmtpConnection();
        $conn->queueResponse(new SmtpResponse(220));
        $conn->queueResponse(new SmtpResponse(250, [
            'mail.example.com',
            'AUTH PLAIN LOGIN CRAM-MD5',
        ]));
        // CRAM-MD5 attempt: 334 challenge with then 535 fail
        $conn->queueResponse(new SmtpResponse(334, [base64_encode('<challenge@server>')]));
        $conn->queueResponse(new SmtpResponse(535, ['Bad']));
        // PLAIN attempt: 235 success
        $conn->queueResponse(new SmtpResponse(235, ['OK']));

        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                credentials: new PasswordCredentials('user', 'pass'),
            ),
            connection: $conn,
        );

        $client->connect();

        $authCommands = array_filter($conn->written, fn($l) => str_starts_with($l, 'AUTH '));
        $this->assertNotEmpty($authCommands);
    }

    public function testCapabilitiesCallsConnect(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $caps = $client->capabilities();

        $this->assertInstanceOf(ServerCapabilities::class, $caps);
        $this->assertNotEmpty($conn->written);
    }

    public function testSendWithPipelining(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $result = $client->send(
            'from@example.com',
            ['a@example.com', 'b@example.com'],
            "Subject: Test\r\n\r\nBody",
        );

        $this->assertTrue($result->allSuccessful());
    }

    public function testSendWithSizeExtension(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send('from@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");

        $mailFrom = null;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'MAIL FROM:')) {
                $mailFrom = $line;
                break;
            }
        }

        $this->assertNotNull($mailFrom);
        $this->assertStringContainsString('SIZE=', $mailFrom);
    }

    public function testSendRendersDsnParametersInStableOrder(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'SIZE 10240000',
            'DSN',
            'SMTPUTF8',
            '8BITMIME',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );
        $dsn = new DsnOptions(
            ret: DsnReturnMode::Headers,
            envid: 'batch+1',
            notify: [DsnNotifyOption::Failure, DsnNotifyOption::Delay],
            orcpt: DsnAddress::fromMailbox('δοκιμή@example.ελ'),
        );

        $result = $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBody",
            $dsn,
        );

        $this->assertSame($dsn, $result->dsn);
        $this->assertSame(
            'MAIL FROM:<from@example.com> SIZE=21 RET=HDRS ENVID=batch+2B1 NOTIFY=failure,delay SMTPUTF8 BODY=8BITMIME',
            $conn->written[1],
        );
        $this->assertSame(
            'RCPT TO:<to@example.com> ORCPT=utf-8;δοκιμή@example.ελ',
            $conn->written[2],
        );
    }

    public function testSendRejectsDsnWhenServerDoesNotAdvertiseIt(): void
    {
        $conn = $this->makeConnection(['mail.example.com']);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('does not support DSN');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBody",
            new DsnOptions(ret: DsnReturnMode::Full),
        );
    }

    public function testSendUsesXtextOrcptWithoutSmtpUtf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'DSN',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBody",
            new DsnOptions(orcpt: DsnAddress::fromMailbox('δοκιμή@example.ελ')),
        );

        $this->assertStringNotContainsString('SMTPUTF8', $conn->written[1]);
        $this->assertSame(
            'RCPT TO:<to@example.com> ORCPT=utf-8;\\x{3B4}\\x{3BF}\\x{3BA}\\x{3B9}\\x{3BC}\\x{3AE}@example.\\x{3B5}\\x{3BB}',
            $conn->written[2],
        );
    }

    /** RFC 6533 §3: Native UTF-8 ORCPT requires SMTPUTF8 on MAIL FROM. */
    public function testNativeUtf8OrcptRequiresSmtpUtf8MailParameter(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'DSN',
            'SMTPUTF8',
            '8BITMIME',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBody",
            new DsnOptions(orcpt: DsnAddress::fromMailbox('δοκιμή@example.ελ')),
        );

        $this->assertStringContainsString('SMTPUTF8', $conn->written[1]);
        $this->assertSame(
            'RCPT TO:<to@example.com> ORCPT=utf-8;δοκιμή@example.ελ',
            $conn->written[2],
        );
    }

    /** RFC 6533 §§4.1 and 4.4: SMTP applies transport capabilities to the DSN output. */
    public function testRendersGlobalDeliveryStatusWithNegotiatedCapabilities(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'DSN',
            'SMTPUTF8',
            '8BITMIME',
        ]);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );
        $report = (new GlobalDeliveryStatusBuilder('mta.example.com'))
            ->fromSmtpResults([
                new SmtpRecipientResult(
                    DsnAddress::fromMailbox('δοκιμή@example.ελ'),
                    550,
                    '5.1.1',
                    'Mailbox άγνωστο',
                ),
            ]);

        $output = $client->renderDeliveryStatusReport($report);

        $this->assertStringContainsString(
            'Content-Type: message/global-delivery-status',
            $output->bytes,
        );
        $this->assertTrue($output->requirements->smtpUtf8);
        $this->assertTrue($output->requirements->eightBitMime);
        $this->assertFalse($output->requirements->binaryMime);
    }

    /** RFC 6533 §§4.1 and 7: Parse and correlate strict global DSN content. */
    public function testParsesAndCorrelatesGlobalDeliveryStatus(): void
    {
        $conn = $this->makeConnection(['mail.example.com']);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );
        $dsn = new DsnOptions(envid: 'message-1');
        $report = new GlobalDeliveryStatus(
            new DsnPerMessageFields(
                reportingMtaType: 'dns',
                reportingMta: 'mta.example.com',
                originalEnvelopeId: 'message-1',
            ),
            [
                new DsnPerRecipientFields(
                    finalRecipient: DsnAddress::fromMailbox('δοκιμή@example.ελ'),
                    action: 'failed',
                    status: '5.1.1',
                ),
            ],
        );

        $parsed = $client->parseDeliveryStatusReport($report->toString(), $dsn);

        $this->assertSame('message-1', $parsed->perMessage->originalEnvelopeId);
        $this->assertSame(
            'δοκιμή@example.ελ',
            $parsed->recipients[0]->finalRecipient->mailbox?->bareAddress(),
        );
    }

    public function testRejectsMismatchedDeliveryStatusEnvelopeId(): void
    {
        $conn = $this->makeConnection(['mail.example.com']);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );
        $report = "Original-Envelope-Id: other-message\r\n"
            . "Reporting-MTA: dns; mta.example.com\r\n\r\n"
            . "Final-Recipient: utf-8;user@example.com\r\n"
            . "Action: failed\r\n"
            . "Status: 5.1.1\r\n";

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('does not match');
        $client->parseDeliveryStatusReport(
            $report,
            new DsnOptions(envid: 'message-1'),
        );
    }

    /** RFC 6533 §5: Render and parse UTF-8 MDN machine readable content. */
    public function testRendersAndParsesInternationalizedMdnReport(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'SMTPUTF8',
            '8BITMIME',
        ]);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );
        $report = new MdnReport(
            reportingUa: 'ua.example.test',
            disposition: 'displayed',
            originalRecipient: DsnAddress::fromMailbox('δοκιμή@example.ελ'),
            finalRecipient: DsnAddress::fromMailbox('παραλήπτης@example.ελ'),
            errors: ['Δεν ήταν δυνατή η εμφάνιση'],
        );

        $output = $client->renderMdnReport($report);
        $parsed = $client->parseMdnReport($report->toString());

        $this->assertStringContainsString(
            'Content-Type: message/global-disposition-notification',
            $output->bytes,
        );
        $this->assertTrue($output->requirements->smtpUtf8);
        $this->assertSame(
            'παραλήπτης@example.ελ',
            $parsed->finalRecipient?->mailbox?->bareAddress(),
        );
        $this->assertSame(['Δεν ήταν δυνατή η εμφάνιση'], $parsed->errors);
    }

    /** RFC 6533 §§4.1 and 5: Validate an internationalized multipart/report. */
    public function testParsesStrictInternationalizedMultipartReport(): void
    {
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection(['mail.example.com']),
        );
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=disposition-notification; boundary="r"',
            '',
            '--r',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Παραλαβή',
            '--r',
            'Content-Type: message/global-disposition-notification',
            '',
            'Reporting-UA: ua.example.test',
            'Final-Recipient: utf-8;παραλήπτης@example.ελ',
            'Disposition: displayed',
            '',
            '--r--',
            '',
        ]);

        $part = $client->parseMultipartReport($message);

        $this->assertSame('multipart/report', $part->fullType());
        $this->assertCount(2, $part->children);
        $this->assertSame(
            'message/global-disposition-notification',
            $part->children[1]->fullType(),
        );
        $output = $client->renderMultipartReport($part);
        $this->assertStringContainsString(
            'Content-Type: multipart/report',
            $output->bytes,
        );
        $this->assertFalse($output->requirements->eightBitMime);
        $parsed = $client->parseMdnMultipartReport($message);
        $this->assertSame(
            'παραλήπτης@example.ελ',
            $parsed->finalRecipient?->mailbox?->bareAddress(),
        );
    }

    /** RFC 6533 §4.5: Enforce decoded report size limits. */
    public function testRejectsOversizedMultipartReportPart(): void
    {
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection(['mail.example.com']),
        );
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=disposition-notification; boundary="r"',
            '',
            '--r',
            'Content-Type: text/plain',
            '',
            '0123456789',
            '--r',
            'Content-Type: message/global-disposition-notification',
            '',
            'Reporting-UA: ua.example.test',
            'Final-Recipient: utf-8;user@example.com',
            'Disposition: displayed',
            '',
            '--r--',
            '',
        ]);

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('Decoded MIME transfer size limit exceeded');
        $client->parseMultipartReport(
            $message,
            new MimeParserConfig(maxDecodedTransferSize: 5),
        );
    }

    /**
     * RFC 6533 §§4.2 and 4.4: Wire shape derived from RFC 3461 Appendix A
     * and the Postfix DSN README: Retain returned message/global content.
     */
    public function testRendersCompleteDsnWithReturnedInternationalizedMessage(): void
    {
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection([
                'mail.example.com',
                'SMTPUTF8',
                '8BITMIME',
                'DSN',
            ]),
        );
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="d"',
            '',
            '--d',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Delivery failed',
            '--d',
            'Content-Type: message/global-delivery-status',
            '',
            'Original-Envelope-Id: job-6533',
            'Reporting-MTA: dns; mta.example.com',
            '',
            'Final-Recipient: utf-8;παραλήπτης@example.ελ',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; mailbox δεν βρέθηκε',
            '',
            '--d',
            'Content-Type: message/global',
            '',
            'From: sender@example.com',
            'To: παραλήπτης@example.ελ',
            'Subject: Δοκιμή',
            '',
            'Περιεχόμενο',
            '--d--',
            '',
        ]);

        $part = $client->parseMultipartReport($message);
        $output = $client->renderMultipartReport($part);

        $this->assertStringContainsString(
            'Content-Type: message/global',
            $output->bytes,
        );
        $this->assertStringContainsString('Subject: Δοκιμή', $output->bytes);
        $this->assertTrue($output->requirements->smtpUtf8);
        $this->assertTrue($output->requirements->eightBitMime);
        $this->assertSame(
            'παραλήπτης@example.ελ',
            $client->parseDeliveryStatusMultipartReport($message)
                ->recipients[0]->finalRecipient?->mailbox?->bareAddress(),
        );
    }

    /**
     * RFC 6533 §5: Complete MDN shape follows RFC 3798 multipart/report
     * practice with native UTF-8 enabled by SMTPUTF8 and 8BITMIME.
     */
    public function testRendersCompleteMdnWithReturnedInternationalizedMessage(): void
    {
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection([
                'mail.example.com',
                'SMTPUTF8',
                '8BITMIME',
            ]),
        );
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=disposition-notification; boundary="m"',
            '',
            '--m',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Disposition notification',
            '--m',
            'Content-Type: message/global-disposition-notification',
            '',
            'Reporting-UA: ua.example.test',
            'Original-Recipient: utf-8;δοκιμή@example.ελ',
            'Final-Recipient: utf-8;παραλήπτης@example.ελ',
            'Disposition: displayed',
            'Failure: Δεν ήταν δυνατή η εμφάνιση',
            '',
            '--m',
            'Content-Type: message/global',
            '',
            'From: sender@example.com',
            'To: παραλήπτης@example.ελ',
            'Subject: Απόδειξη',
            '',
            'Το μήνυμα εμφανίστηκε',
            '--m--',
            '',
        ]);

        $part = $client->parseMultipartReport($message);
        $output = $client->renderMultipartReport($part);
        $parsed = $client->parseMdnMultipartReport($message);

        $this->assertStringContainsString(
            'Content-Type: message/global-disposition-notification',
            $output->bytes,
        );
        $this->assertStringContainsString('Subject: Απόδειξη', $output->bytes);
        $this->assertTrue($output->requirements->smtpUtf8);
        $this->assertTrue($output->requirements->eightBitMime);
        $this->assertSame(
            'παραλήπτης@example.ελ',
            $parsed->finalRecipient?->mailbox?->bareAddress(),
        );
        $this->assertSame(['Δεν ήταν δυνατή η εμφάνιση'], $parsed->failures);
    }

    /**
     * RFC 6533 §4.5: A 7-bit-only next hop must encode the
     * internationalized returned message instead of emitting raw UTF-8.
     */
    public function testRendersCompleteReportForSevenBitOnlyNextHop(): void
    {
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection(['mail.example.com']),
        );
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="7"',
            '',
            '--7',
            'Content-Type: text/plain',
            '',
            'Failure',
            '--7',
            'Content-Type: message/global-delivery-status',
            '',
            'Reporting-MTA: dns; mta.example.com',
            'Final-Recipient: utf-8;παραλήπτης@example.ελ',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; недоступен',
            '',
            '--7',
            'Content-Type: message/global',
            '',
            'Subject: Δοκιμή',
            '',
            'Περιεχόμενο',
            '--7--',
            '',
        ]);

        $output = $client->renderMultipartReport(
            $client->parseMultipartReport($message),
        );

        $this->assertSame(0, preg_match('/[^\x00-\x7F]/', $output->bytes));
        $this->assertFalse($output->requirements->smtpUtf8);
        $this->assertFalse($output->requirements->eightBitMime);
    }

    /**
     * RFC 3030 §4.1: Binary report output requires CHUNKING
     * before it can be sent with BINARYMIME.
     */
    public function testBinaryMultipartReportRequiresChunking(): void
    {
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="b"',
            '',
            '--b',
            'Content-Type: text/plain',
            '',
            'Failure',
            '--b',
            'Content-Type: message/global-delivery-status',
            '',
            'Reporting-MTA: dns; mta.example.com',
            'Final-Recipient: utf-8;user@example.com',
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--b',
            'Content-Type: message/global',
            'Content-Transfer-Encoding: binary',
            '',
            "Subject: Binary\r\n\r\nPayload\0with binary octet",
            '--b--',
            '',
        ]);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection([
                'mail.example.com',
                'BINARYMIME',
            ]),
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('without CHUNKING');
        $client->renderMultipartReport($client->parseMultipartReport($message));
    }

    /** RFC 3030 §4.1: CHUNKING permits binary multipart/report output. */
    public function testBinaryMultipartReportUsesChunking(): void
    {
        $message = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="b"',
            '',
            '--b',
            'Content-Type: text/plain',
            '',
            'Failure',
            '--b',
            'Content-Type: message/global-delivery-status',
            '',
            'Reporting-MTA: dns; mta.example.com',
            'Final-Recipient: utf-8;user@example.com',
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--b',
            'Content-Type: message/global',
            'Content-Transfer-Encoding: binary',
            '',
            "Subject: Binary\r\n\r\nPayload\0with binary octet",
            '--b--',
            '',
        ]);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $this->makeConnection([
                'mail.example.com',
                'BINARYMIME',
                'CHUNKING',
            ]),
        );

        $output = $client->renderMultipartReport(
            $client->parseMultipartReport($message),
        );

        $this->assertTrue($output->requirements->binaryMime);
    }

    public function testProcessQueueSendsEtrn(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'ETRN',
            'SIZE 10240000',
        ]);
        $conn->queueResponse(new SmtpResponse(250, ['OK']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None, localhost: 'myhost.local'),
            connection: $conn,
        );

        $client->processQueue();

        $this->assertSame('ETRN myhost.local', $conn->written[1]);
    }

    public function testProcessQueueWithExplicitHost(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'ETRN',
        ]);
        $conn->queueResponse(new SmtpResponse(252, ['OK']));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->processQueue('remote.example.com');

        $this->assertSame('ETRN remote.example.com', $conn->written[1]);
    }

    public function testProcessQueueNoopWithoutEtrn(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->processQueue();

        $this->assertCount(1, $conn->written);
    }

    public function testSendWithEaiAddressIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'SIZE 10240000',
            'PIPELINING',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send('ünîcödé@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");

        $mailFrom = null;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'MAIL FROM:')) {
                $mailFrom = $line;
                break;
            }
        }

        $this->assertNotNull($mailFrom);
        $this->assertMatchesRegularExpression(
            '/^MAIL FROM:<ünîcödé@example\.com> SIZE=\d+ SMTPUTF8 BODY=8BITMIME$/u',
            $mailFrom,
        );
    }

    public function testSendWithEaiRecipientAcceptsUtf8Rcpt251Response(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(251, ['Usuario <tö@example.com>']));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $result = $client->send(
            'from@example.com',
            'tö@example.com',
            "Subject: Test\r\n\r\nBody",
        );

        $this->assertTrue($result->allSuccessful());
        $this->assertSame('RCPT TO:<tö@example.com>', $conn->written[2]);
    }

    public function testSendWithEaiRecipientIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'SIZE 10240000',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send('from@example.com', 'tö@example.com', "Subject: Test\r\n\r\nBody");

        $mailFrom = null;
        foreach ($conn->written as $line) {
            if (str_starts_with($line, 'MAIL FROM:')) {
                $mailFrom = $line;
                break;
            }
        }

        $this->assertNotNull($mailFrom);
        $this->assertStringContainsString('SMTPUTF8', $mailFrom);
    }

    #[DataProvider('internationalizedAddresses')]
    public function testIssueInternationalizedSenderExamples(string $address): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send($address, 'to@example.com', "Subject: Test\r\n\r\nBody");

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    #[DataProvider('internationalizedAddresses')]
    public function testIssueInternationalizedRecipientExamples(string $address): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send('from@example.com', $address, "Subject: Test\r\n\r\nBody");

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /**
     * Validate RFC 6531 §3.3: Internationalized mailbox local parts and U label
     * domains are accepted when server advertises SMTPUTF8.
     */
    public static function internationalizedAddresses(): array
    {
        return [
            ['Ótzï-fón-GlüϷgor@Gundernhausen.com'],
            ['用户@例子.公司'],
            ['δοκιμή@παράδειγμα.ελ'],
        ];
    }

    public function testInternationalizedHeaderIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Привет\r\n\r\nASCII body",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    public function testInvalidUtf8HeaderIsRejected(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('Invalid message headers');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: \xC3\x28\r\n\r\nBody",
        );
    }

    public function testNonAsciiHeaderFieldNameIsRejected(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('Invalid message headers');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Sübject: Test\r\n\r\nBody",
        );
    }

    public function testHeaderControlCharacterIsRejected(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('Invalid message headers');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: bad\x01value\r\n\r\nBody",
        );
    }

    /** RFC 6532 §3.2: UTF-8 is allowed in structured header fields. */
    public function testUtf8StructuredHeadersRequireSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "From: José <δοκιμή@παράδειγμα.ελ>\r\n"
            . "Message-ID: <δοκιμή@παράδειγμα.ελ>\r\n"
            . "In-Reply-To: <ответ@пример.рф>\r\n"
            . "References: <старый@пример.рф>\r\n"
            . "Received: from host (комментарий) by mx.example;"
            . " for <δοκιμή@παράδειγμα.ελ>;\r\n"
            . "Subject: Привет (мир)\r\n"
            . "\r\n"
            . "Body",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /** RFC 6532 §3.7: Content Type message/global contains internationalized headers. */
    public function testMessageGlobalWithUtf8HeadersRequiresSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Content-Type: message/global\r\n"
            . "\r\n"
            . "From: José <δοκιμή@παράδειγμα.ελ>\r\n"
            . "Subject: Привет\r\n"
            . "\r\n"
            . "Body",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /** RFC 6532 §3.2: Malformed structured fields must not be transported. */
    #[DataProvider('malformedStructuredHeaders')]
    public function testMalformedStructuredHeadersAreRejected(string $header): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                'to@example.com',
                $header . "\r\n\r\nBody",
            );
            self::fail('Expected malformed structured headers to be rejected');
        } catch (SmtpException $e) {
            $this->assertStringContainsString('Invalid message headers', $e->getMessage());
        }

        $this->assertNotContains('MAIL FROM:', $conn->written);
    }

    public static function malformedStructuredHeaders(): array
    {
        return [
            'invalid address' => ['To: invalid address'],
            'invalid message id' => ['Message-ID: not-a-message-id'],
            'invalid content type parameter' => ['Content-Type: text/plain; name="unterminated'],
            'invalid received address literal' => ['Received: by [bad\\literal]'],
        ];
    }

    public function testNestedInternationalizedHeaderIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"part\"\r\n"
            . "\r\n"
            . "--part\r\n"
            . "Content-Type: text/plain\r\n"
            . "Subject: Привет\r\n"
            . "\r\n"
            . "Body\r\n"
            . "--part--\r\n",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    public function testNestedMessageRfc822InternationalizedHeaderIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"part\"\r\n"
            . "\r\n"
            . "--part\r\n"
            . "Content-Type: message/rfc822\r\n"
            . "\r\n"
            . "Subject: Привет\r\n"
            . "\r\n"
            . "Body\r\n"
            . "--part--\r\n",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    public function testFoldedInternationalizedHeaderIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Hello\r\n\tПривет\r\n\r\nBody",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    public function testEncodedWordHeaderDoesNotRequireSmtputf8(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: =?UTF-8?B?UHJpdmV0?=\r\n\r\nBody",
        );

        $this->assertStringNotContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /** RFC 6532 §3.6: Direct UTF-8 may coexist with legacy encoded words. */
    public function testMixedEncodedWordAndDirectUtf8HeaderRequiresSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: =?UTF-8?B?UHJpdmV0?= Привет\r\n\r\nBody",
        );

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /** RFC 6532 §3.6: Encoded word display names remain interoperable. */
    public function testEncodedWordDisplayNameDoesNotRequireSmtputf8(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "To: =?UTF-8?B?Sm9zw6k=?= <user@example.com>\r\n\r\nBody",
        );

        $this->assertStringNotContainsString('SMTPUTF8', $this->mailFromCommand($conn));
    }

    /** RFC 6532 §3.6: encoded-words cannot make structured fields invalid. */
    public function testEncodedWordInMessageIdIsRejected(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        try {
            $client->send(
                'from@example.com',
                'to@example.com',
                "Message-ID: =?UTF-8?B?eA==?=\r\n\r\nBody",
            );
            self::fail('Expected invalid encoded-word Message-ID to be rejected');
        } catch (SmtpException $e) {
            $this->assertStringContainsString('Invalid message headers', $e->getMessage());
        }

        $this->assertNotContains('MAIL FROM:', $conn->written);
    }

    public function testResourceBackedMessageWithInternationalizedHeaderIncludesSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $stream = tmpfile();
        self::assertIsResource($stream);
        fwrite($stream, "Subject: Привет\r\n\r\nBody");
        rewind($stream);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send('from@example.com', 'to@example.com', $stream);

        $this->assertStringContainsString('SMTPUTF8', $this->mailFromCommand($conn));
        fclose($stream);
    }

    /** RFC 6532 §4: Invalid UTF-8 must not bypass SMTPUTF8 inspection. */
    public function testInvalidUtf8InResourceBackedHeaderIsRejected(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $stream = tmpfile();
        self::assertIsResource($stream);
        fwrite($stream, "Subject: \xC3\r\n\r\nBody");
        rewind($stream);

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('Invalid message headers');
        try {
            $client->send('from@example.com', 'to@example.com', $stream);
        } finally {
            fclose($stream);
        }
    }

    public function testEightBitBodyAloneDoesNotIncludeSmtputf8(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            '8BITMIME',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nПривет",
        );

        $mailFrom = $this->mailFromCommand($conn);
        $this->assertStringNotContainsString('SMTPUTF8', $mailFrom);
        $this->assertStringContainsString('BODY=8BITMIME', $mailFrom);
    }

    public function testBinaryBodyUsesBinaryMimeAndChunking(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'BINARYMIME',
            'CHUNKING',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBinary\0body",
        );

        $this->assertStringContainsString(
            'BODY=BINARYMIME',
            $this->mailFromCommand($conn),
        );
        $this->assertContains('BDAT 28 LAST', $conn->written);
        $this->assertNotContains('DATA', $conn->written);
    }

    /** RFC 6532 §3.5: Binary message/global transport needs BINARYMIME. */
    public function testInternationalizedHeaderWithBinaryBodyUsesBinaryMime(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'BINARYMIME',
            'CHUNKING',
            'SMTPUTF8',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Привет\r\n\r\nBinary\0body",
        );

        $mailFrom = $this->mailFromCommand($conn);
        $this->assertStringContainsString('SMTPUTF8', $mailFrom);
        $this->assertStringContainsString('BODY=BINARYMIME', $mailFrom);
        $this->assertContains('BDAT 36 LAST', $conn->written);
    }

    public function testBinaryBodyRequiresChunking(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'BINARYMIME',
        ]);
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('CHUNKING');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Test\r\n\r\nBinary\0body",
        );
    }

    public function testInternationalizedHeaderThrowsWithoutServerSupport(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('SMTPUTF8');
        $client->send(
            'from@example.com',
            'to@example.com',
            "Subject: Привет\r\n\r\nASCII body",
        );
    }

    public function testSmtputf8WithoutEightBitMimeThrows(): void
    {
        $conn = $this->makeConnection([
            'mail.example.com',
            'SMTPUTF8',
        ]);
        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('8-bit message data');
        $client->send(
            'δοκιμή@παράδειγμα.ελ',
            'to@example.com',
            "Subject: Test\r\n\r\nBody",
        );
    }

    public function testSendWithEaiThrowsWithoutServerSupport(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $this->expectException(SmtpException::class);
        $this->expectExceptionMessage('SMTPUTF8');
        $client->send('ünîcödé@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");
    }

    private function mailFromCommand(FakeSmtpConnection $connection): string
    {
        foreach ($connection->written as $line) {
            if (str_starts_with($line, 'MAIL FROM:')) {
                return $line;
            }
        }

        self::fail('MAIL FROM command was not written');
    }

    public function testSendDelegatesToDefaultStrategy(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(
                security: SecureMode::None,
                strategy: new DefaultSendDataStrategy(),
            ),
            connection: $conn,
        );

        $result = $client->send('from@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");

        $this->assertTrue($result->allSuccessful());
    }

    public function testSendWithoutExplicitStrategyUsesDefault(): void
    {
        $conn = $this->makeConnection($this->defaultEhloLines());
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(250));
        $conn->queueResponse(new SmtpResponse(354));
        $conn->queueResponse(new SmtpResponse(250));

        $client = new SmtpClient(
            new SmtpConfig(security: SecureMode::None),
            connection: $conn,
        );

        $result = $client->send('from@example.com', 'to@example.com', "Subject: Test\r\n\r\nBody");

        $this->assertTrue($result->allSuccessful());
    }
}
