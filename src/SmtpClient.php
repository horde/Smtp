<?php

declare(strict_types=1);

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Ralf Lang <ralf.lang@horde.org>
 * @author Michael Slusarz <slusarz@horde.org>
 */

namespace Horde\Smtp;

use Horde\Mime\Dsn\DsnOptions;
use Horde\Idna\Exception as IdnaException;
use Horde\Idna\Idna;
use Horde\Mime\Dsn\DsnReportOutput;
use Horde\Mime\Dsn\DsnReportPartSelector;
use Horde\Mime\Dsn\DsnReportConfig;
use Horde\Mime\Dsn\DsnAddressValidationMode;
use Horde\Mime\Dsn\DsnTransportRequirements;
use Horde\Mime\Dsn\GlobalDeliveryStatus;
use Horde\Mime\Dsn\GlobalDeliveryStatusBuilder;
use Horde\Mime\Dsn\GlobalDeliveryStatusParser;
use Horde\Mime\Encoding\EncodingDetector;
use Horde\Mime\Headers\HeaderCollection;
use Horde\Mime\MdnReport;
use Horde\Mime\MdnReportParser;
use Horde\Mime\MessageRenderer;
use Horde\Mime\MimeParser;
use Horde\Mime\MimeParserConfig;
use Horde\Mime\Part;
use Horde\Mime\ReportValidationMode;
use Horde\Mime\Rfc6532Mode;
use Horde\Mime\MimeException;
use Horde\Socket\Client\Client;
use Horde\Socket\Client\ConnectionConfig;
use Horde\Socket\Client\Exception\SocketException;
use Horde\Socket\Client\SecureMode;
use Horde\EventDispatcher\NullEventDispatcher;
use Horde\Smtp\Event\AuthenticationFailed;
use Horde\Smtp\Event\AuthenticationSucceeded;
use Horde\Smtp\Event\ConnectionClosed;
use Horde\Smtp\Event\ConnectionEstablished;
use Horde\Smtp\Event\MessageSent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;
use stdClass;
use InvalidArgumentException;

/**
 * SMTP/LMTP client.
 *
 * Composes Connection + Authenticators + ServerCapabilities + Protocol
 * into a single public API. Replaces Horde_Smtp (lib/).
 *
 * @api-unstable Interface may change before 2.1 stable.
 */
final class SmtpClient
{
    private ?TcpSmtpConnection $ownConnection = null;
    private ?SmtpConnection $connection;
    private ?ServerCapabilities $capabilities = null;
    private Debug $debug;
    private EventDispatcherInterface $eventDispatcher;
    private SendDataStrategy $sendDataStrategy;
    private ?SecureMode $securityOverride = null;

    /** @var Authenticator[] */
    private array $resolvedAuthenticators;

    /**
     * @param SmtpConfig $config  Connection and credential settings.
     * @param Protocol $protocol  SMTP or LMTP behavioral variant.
     * @param Authenticator[] $authenticators  Override auto-detection with explicit list.
     * @param SmtpConnection|null $connection  Inject a pre-existing connection.
     *     A TcpSmtpConnection is created on connect() if null is supplied.
     */
    public function __construct(
        private readonly SmtpConfig $config,
        private readonly Protocol $protocol = Protocol::Smtp,
        private readonly array $authenticators = [],
        ?SmtpConnection $connection = null,
    ) {
        $protocol->validatePort($config->port);
        $this->debug = $config->debug ?? new NullDebug();
        $this->eventDispatcher = $config->eventDispatcher ?? new NullEventDispatcher();
        $this->connection = $connection;
        $this->resolvedAuthenticators = $authenticators !== []
            ? $authenticators
            : $this->defaultAuthenticators();

        $strategy = $config->strategy;
        $this->sendDataStrategy = $strategy instanceof SendDataStrategy
            ? $strategy
            : new DefaultSendDataStrategy();
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
        }
    }

    /**
     * Connect, negotiate TLS, discover capabilities and authenticate.
     */
    public function connect(): ServerCapabilities
    {
        if ($this->capabilities !== null) {
            return $this->capabilities;
        }

        $this->ensureConnection();

        $this->connection->readResponse(220);

        $this->capabilities = $this->hello();

        $security = $this->securityOverride ?? $this->config->security;
        if ($security === SecureMode::Tls && !$this->isSecureConnection()) {
            $this->negotiateStartTls();
            $this->capabilities = $this->hello();
        }

        $this->checkRequiredExtensions();

        if ($this->config->credentials !== null) {
            $this->authenticate();
        }

        $this->eventDispatcher->dispatch(new ConnectionEstablished(
            'Connected to ' . $this->config->host,
            [
                'host' => $this->config->host,
                'port' => $this->config->port,
                'secure' => $this->isSecureConnection(),
            ],
        ));

        return $this->capabilities;
    }

    /**
     * Send a message.
     *
     * @param string $from  Sender bare address (user@domain).
     * @param string|string[] $to  Recipient address(es).
     * @param string|resource $data  Message content (headers + body).
     */
    public function send(
        string $from,
        string|array $to,
        mixed $data,
        ?DsnOptions $dsn = null,
    ): SendResult
    {
        $recipients = (array) $to;
        MailboxValidator::assertValid($from, 'sender');
        foreach ($recipients as $recipient) {
            if (!is_string($recipient)) {
                throw new InvalidArgumentException('Recipient mailbox must be a string');
            }
            MailboxValidator::assertValid($recipient, 'recipient');
        }

        $this->connect();

        $stream = $this->prepareDataStream($data);
        $smtpUtf8 = $this->containsNonAscii($from, $recipients)
            || $this->containsNonAsciiHeaders($stream);
        if ($dsn !== null) {
            $orcpt = $dsn->orcptParameter($this->capabilities);
            $smtpUtf8 = $smtpUtf8
                || ($orcpt !== null && preg_match('/[^\x00-\x7F]/', $orcpt) === 1);
        }
        if ($smtpUtf8 && !$this->capabilities->supportsInternationalized()) {
            fclose($stream);
            throw new SmtpException(
                'Server does not support internationalized messages (SMTPUTF8)',
            );
        }

        $bodyEncoding = $this->detectBodyEncoding($stream);
        $size = (int) ftell($stream);
        rewind($stream);

        if ($dsn !== null && !$this->capabilities->supports('DSN')) {
            fclose($stream);
            throw new SmtpException('Server does not support DSN parameters');
        }

        $mailCmd = $this->buildMailFrom(
            $from,
            $size,
            $bodyEncoding,
            $smtpUtf8,
            $dsn,
        );
        $recipCmds = [];
        foreach ($recipients as $addr) {
            $orcpt = $dsn?->orcptParameter($this->capabilities);
            $recipCmds[$addr] = 'RCPT TO:<' . $addr . '>'
                . ($orcpt === null ? '' : ' ' . $orcpt);
        }

        $envelope = new SendEnvelope($mailCmd, $recipCmds, $bodyEncoding, $dsn);

        try {
            $result = $this->sendDataStrategy->send(
                $this,
                $envelope,
                $stream,
                $size,
                $recipients,
            );

            $this->eventDispatcher->dispatch(new MessageSent(
                'Message sent',
                [
                    'from' => $from,
                    'recipients' => $recipients,
                    'size' => $size,
                ],
            ));

            return $result;
        } finally {
            fclose($stream);
        }
    }

    public function capabilities(): ServerCapabilities
    {
        return $this->connect();
    }

    /**
     * Render the RFC 6533 global delivery-status report for this connection.
     *
     */
    public function renderDeliveryStatusReport(
        GlobalDeliveryStatus $report,
    ): DsnReportOutput {
        $capabilities = $this->connect();
        $output = (new DsnReportPartSelector())->select($report, $capabilities);

        try {
            $output->assertSupported($capabilities);
        } catch (MimeException $e) {
            throw new SmtpException(
                'Server cannot transport the delivery-status report: ' . $e->getMessage(),
                previous: $e,
            );
        }

        if (
            $output->requirements->binaryMime
            && !$capabilities->supportsChunking()
        ) {
            throw new SmtpException(
                'Server cannot transport a binary delivery-status report without CHUNKING',
            );
        }

        return $output;
    }

    /**
     * Build a typed global DSN from SMTP/LMTP recipient outcomes.
     */
    public function buildDeliveryStatusReport(
        SendResult $result,
        string $reportingMta,
    ): GlobalDeliveryStatus {
        return (new GlobalDeliveryStatusBuilder($reportingMta))
            ->fromSmtpResults(
                $result->recipientResults(),
                $result->dsn?->envid,
            );
    }

    /**
     * Parse an RFC 6533 global delivery-status body.
     *
     * Parsing is strict by default.
     */
    public function parseDeliveryStatusReport(
        string $body,
        ?DsnOptions $expectedDsn = null,
    ): GlobalDeliveryStatus {
        try {
            $report = (new GlobalDeliveryStatusParser())->parse(
                $body,
                new DsnReportConfig(validation: DsnAddressValidationMode::Strict),
            );
        } catch (MimeException $e) {
            throw new SmtpException(
                'Invalid internationalized delivery-status report: ' . $e->getMessage(),
                previous: $e,
            );
        }

        if (
            $expectedDsn?->envid !== null
            && $report->perMessage->originalEnvelopeId !== $expectedDsn->envid
        ) {
            throw new SmtpException(
                'Delivery-status report does not match the submitted ENVID',
            );
        }

        return $report;
    }

    /**
     * Render the RFC 6533 internationalized message disposition notification.
     */
    public function renderMdnReport(MdnReport $report): DsnReportOutput
    {
        $capabilities = $this->connect();
        $output = (new DsnReportPartSelector())->selectMdn($report, $capabilities);

        try {
            $output->assertSupported($capabilities);
        } catch (MimeException $e) {
            throw new SmtpException(
                'Server cannot transport the disposition-notification report: '
                . $e->getMessage(),
                previous: $e,
            );
        }

        if (
            $output->requirements->binaryMime
            && !$capabilities->supportsChunking()
        ) {
            throw new SmtpException(
                'Server cannot transport a binary disposition-notification report without CHUNKING',
            );
        }

        return $output;
    }

    /**
     * Render a complete RFC 6533 multipart/report message.
     */
    public function renderMultipartReport(Part $report): DsnReportOutput
    {
        $capabilities = $this->connect();
        $mask = EncodingDetector::ALLOW_7BIT;
        if ($capabilities->supports8BitMime()) {
            $mask |= EncodingDetector::ALLOW_8BIT;
        }
        if ($capabilities->supportsBinaryMime()) {
            $mask |= EncodingDetector::ALLOW_BINARY;
        }

        try {
            $bytes = MessageRenderer::render(
                $report,
                new HeaderCollection(),
                encodingMask: $mask,
                mode: Rfc6532Mode::Enabled,
            );
        } catch (MimeException $e) {
            throw new SmtpException(
                'Unable to render multipart/report: ' . $e->getMessage(),
                previous: $e,
            );
        }

        $encoding = EncodingDetector::recommend(
            EncodingDetector::detect($bytes),
            'message',
            $mask,
        );
        $output = new DsnReportOutput(
            bytes: $bytes,
            requirements: new DsnTransportRequirements(
                smtpUtf8: preg_match('/[^\x00-\x7F]/', $bytes) === 1,
                eightBitMime: $encoding->value === '8bit',
                binaryMime: $encoding->value === 'binary',
            ),
        );

        try {
            $output->assertSupported($capabilities);
        } catch (MimeException $e) {
            throw new SmtpException(
                'Server cannot transport the multipart/report: ' . $e->getMessage(),
                previous: $e,
            );
        }
        if (
            $output->requirements->binaryMime
            && !$capabilities->supportsChunking()
        ) {
            throw new SmtpException(
                'Server cannot transport a binary multipart/report without CHUNKING',
            );
        }

        return $output;
    }

    /**
     * Parse MDN Report
     *
     * RFC 6533 internationalized message disposition notification
     */
    public function parseMdnReport(string $body): MdnReport
    {
        try {
            return (new MdnReportParser())->parse(
                $body,
                new DsnReportConfig(validation: DsnAddressValidationMode::Strict),
            );
        } catch (MimeException $e) {
            throw new SmtpException(
                'Invalid internationalized disposition-notification report: '
                . $e->getMessage(),
                previous: $e,
            );
        }
    }

    /**
     * Parse and strictly validate an RFC 6533 multipart/report container.
     */
    public function parseMultipartReport(
        string $message,
        ?MimeParserConfig $limits = null,
    ): Part
    {
        $limits ??= new MimeParserConfig();

        try {
            return MimeParser::parse(
                $message,
                new MimeParserConfig(
                    forceMime: true,
                    strictHeaders: true,
                    reportValidation: ReportValidationMode::Strict,
                    maxNestingLevel: $limits->maxNestingLevel,
                    maxReportNestingLevel: $limits->maxReportNestingLevel,
                    maxDecodedTransferSize: $limits->maxDecodedTransferSize,
                ),
            );
        } catch (MimeException $e) {
            throw new SmtpException(
                'Invalid multipart/report message: ' . $e->getMessage(),
                previous: $e,
            );
        }
    }

    /**
     * Parse the structured delivery-status part of a multipart/report.
     */
    public function parseDeliveryStatusMultipartReport(
        string $message,
        ?DsnOptions $expectedDsn = null,
    ): GlobalDeliveryStatus {
        $part = $this->parseMultipartReport($message);
        $this->assertMultipartReportType($part, 'delivery-status', [
            'message/delivery-status',
            'message/global-delivery-status',
        ]);

        return $this->parseDeliveryStatusReport(
            $this->multipartReportBody($part),
            $expectedDsn,
        );
    }

    /**
     * Parse the structured disposition-notification part of a multipart/report.
     */
    public function parseMdnMultipartReport(string $message): MdnReport
    {
        $part = $this->parseMultipartReport($message);
        $this->assertMultipartReportType($part, 'disposition-notification', [
            'message/disposition-notification',
            'message/global-disposition-notification',
        ]);

        return $this->parseMdnReport($this->multipartReportBody($part));
    }

    /**
     * @param list<string> $allowedTypes
     */
    private function assertMultipartReportType(
        Part $part,
        string $reportType,
        array $allowedTypes,
    ): void {
        if (
            strtolower((string) $part->contentType()->param('report-type'))
                !== $reportType
            || !isset($part->children[1])
            || !in_array($part->children[1]->fullType(), $allowedTypes, true)
        ) {
            throw new SmtpException(
                'multipart/report does not contain the expected ' . $reportType . ' part',
            );
        }
    }

    private function multipartReportBody(Part $part): string
    {
        $body = $part->children[1]->body;
        if (!is_string($body)) {
            throw new SmtpException(
                'multipart/report status part is not available as decoded bytes',
            );
        }

        return $body;
    }

    public function isSecureConnection(): bool
    {
        if ($this->connection instanceof TcpSmtpConnection) {
            return $this->connection->isSecure();
        }

        return false;
    }

    public function noop(): void
    {
        $this->connect();
        $this->connection->write('NOOP');
        $this->connection->readResponse(250);
    }

    public function reset(): void
    {
        $this->connect();
        $this->connection->write('RSET');
        $this->connection->readResponse(250);
    }

    /**
     * VRFY: Verify a mailbox or user name (RFC 5321 §4.1.1.6 and RFC 6531 §3.7.4.2).
     *
     * @param string $query  Mailbox or user name to verify.
     * @return SmtpResponse  Server response including any UTF-8 text.
     */
    public function verify(string $query): SmtpResponse
    {
        return $this->lookup('VRFY', $query);
    }

    /**
     * EXPN: Expand a mailing list or alias (RFC 5321 §4.1.1.6 and RFC 6531 §3.7.4.2).
     *
     * @param string $query  Mailing list or alias to expand.
     * @return SmtpResponse  Server response including any UTF-8 text.
     */
    public function expand(string $query): SmtpResponse
    {
        return $this->lookup('EXPN', $query);
    }

    /**
     * Request the server to start processing its mail queue (RFC 1985 ETRN).
     *
     * NOOP if the server does not advertise ETRN.
     *
     * @param ?string $host  Queue node name. Defaults to the configured localhost.
     */
    public function processQueue(?string $host = null): void
    {
        $this->connect();

        if (!$this->capabilities->supports('ETRN')) {
            return;
        }

        $host ??= $this->config->localhost ?? gethostname() ?: 'localhost';

        $this->connection->write('ETRN ' . $host);
        $this->connection->readResponse([250, 251, 252, 253]);
    }

    public function close(): void
    {
        if ($this->connection === null) {
            return;
        }

        $wasConnected = $this->capabilities !== null;

        $connected = $this->connection instanceof TcpSmtpConnection
            ? $this->connection->isConnected()
            : true;

        if ($this->capabilities !== null && $connected) {
            try {
                $this->connection->write('QUIT');
                $this->connection->readResponse(221);
            } catch (Throwable) {
            }

            if ($this->connection instanceof TcpSmtpConnection) {
                $this->connection->close();
            }
        }

        if ($this->ownConnection !== null) {
            $this->ownConnection = null;
        }

        $this->connection = null;
        $this->capabilities = null;

        if ($wasConnected) {
            $this->eventDispatcher->dispatch(new ConnectionClosed(
                'Disconnected from ' . $this->config->host,
                [
                    'host' => $this->config->host,
                    'port' => $this->config->port,
                ],
            ));
        }
    }

    /**
     * Switch security mode to TLS for the next connection.
     *
     * Used by strategies which need to reconnect with STARTTLS.
     * Call close() before this and then connect() after.
     */
    public function upgradeToTls(): void
    {
        $this->securityOverride = SecureMode::Tls;
    }

    /**
     * Send the MAIL FROM and RCPT TO commands.
     */
    public function sendEnvelope(SendEnvelope $envelope): void
    {
        if ($this->capabilities->supportsPipelining()) {
            $this->connection->write(
                array_merge([$envelope->mailCmd], array_values($envelope->recipientCmds)),
            );

            $this->connection->readResponse(250);

            $failedRecipients = [];
            foreach ($envelope->recipientCmds as $addr => $cmd) {
                try {
                    $this->connection->readResponse([250, 251]);
                } catch (SmtpException $e) {
                    $failedRecipients[$addr] = $e;
                }
            }

            if ($failedRecipients !== []) {
                $this->reset();
                throw $this->recipientsException(
                    'Recipient(s) rejected',
                    $failedRecipients,
                    $envelope->dsn,
                );
            }
        } else {
            $this->connection->write($envelope->mailCmd);
            $this->connection->readResponse(250);

            foreach ($envelope->recipientCmds as $addr => $cmd) {
                $this->connection->write($cmd);
                try {
                    $this->connection->readResponse([250, 251]);
                } catch (SmtpException $e) {
                    $this->reset();
                    throw $this->recipientsException(
                        'Recipient rejected: ' . $addr,
                        [$addr => $e],
                        $envelope->dsn,
                    );
                }
            }
        }
    }

    /**
     * Transmit message data via DATA or BDAT as appropriate.
     *
     * @param resource $stream  Prepared message stream.
     * @param int $size  Total byte size.
     * @param ?string $bodyEncoding  Detected encoding (8bit, binary, null).
     */
    public function transmitData(mixed $stream, int $size, ?string $bodyEncoding): void
    {
        $chunking = $this->capabilities->supportsChunking();
        $chunkSize = $this->config->chunkSize;
        $chunkForce = $bodyEncoding === 'binary';

        if ($chunking && $chunkSize > 0 && ($chunkForce || $size > $chunkSize)) {
            $this->sendBdat($stream, $size, $chunkSize);
        } else {
            $this->sendData($stream);
        }
    }

    /**
     * Read the final response(s) after data transmission.
     *
     * @param string[] $recipients
     */
    public function readDataResponse(
        array $recipients,
        ?DsnOptions $dsn = null,
    ): SendResult
    {
        return match ($this->protocol) {
            Protocol::Smtp => $this->readSmtpDataResponse($recipients, $dsn),
            Protocol::Lmtp => $this->readLmtpDataResponse($recipients, $dsn),
        };
    }

    // private helpers

    private function ensureConnection(): void
    {
        if ($this->connection !== null) {
            return;
        }

        $secure = $this->securityOverride ?? $this->config->security;
        if ($secure === SecureMode::Tls) {
            $secure = SecureMode::None;
        }

        try {
            $client = new Client(
                new ConnectionConfig(
                    host: $this->asciiHostname($this->config->host),
                    port: $this->config->port,
                    secure: $secure,
                    connectTimeout: $this->config->timeout,
                    readTimeout: $this->config->timeout,
                    context: $this->config->context,
                ),
            );
        } catch (SocketException $e) {
            throw new ConnectionException(
                'Failed to connect to ' . $this->config->host . ':' . $this->config->port,
                previous: $e,
            );
        }

        $this->ownConnection = new TcpSmtpConnection($client, $this->debug);
        $this->connection = $this->ownConnection;
    }

    private function hello(): ServerCapabilities
    {
        $hostname = $this->asciiHostname(
            $this->config->localhost ?? gethostname() ?: 'localhost',
        );

        $this->connection->write($this->protocol->greeting() . ' ' . $hostname);

        try {
            $resp = $this->connection->readResponse(250);
        } catch (SmtpException $e) {
            if ($e->smtpCode === 502 && $this->protocol === Protocol::Smtp) {
                $this->connection->write('HELO ' . $hostname);
                try {
                    $this->connection->readResponse(250);
                } catch (SmtpException) {
                    throw $e;
                }
                return new ServerCapabilities([]);
            }
            throw $e;
        }

        $extensions = [];
        foreach ($resp->lines as $line) {
            $parts = explode(' ', $line, 2);
            $name = strtoupper($parts[0]);
            $extensions[$name] = $parts[1] ?? true;
        }

        return new ServerCapabilities($extensions);
    }

    private function asciiHostname(string $hostname): string
    {
        if (
            filter_var($hostname, FILTER_VALIDATE_IP) !== false
            || (
                str_starts_with($hostname, '[')
                && str_ends_with($hostname, ']')
                && filter_var(substr($hostname, 1, -1), FILTER_VALIDATE_IP) !== false
            )
        ) {
            return $hostname;
        }

        try {
            $ascii = Idna::create()->encode($hostname);
        } catch (IdnaException $e) {
            throw new InvalidArgumentException(
                'Invalid SMTP hostname: ' . $hostname,
                previous: $e,
            );
        }

        if (
            $ascii === ''
            || strlen($ascii) > 255
            || preg_match('/[^\x00-\x7F]/', $ascii) === 1
        ) {
            throw new InvalidArgumentException('Invalid SMTP hostname: ' . $hostname);
        }

        foreach (explode('.', $ascii) as $label) {
            if (
                $label === ''
                || strlen($label) > 63
                || str_starts_with($label, '-')
                || str_ends_with($label, '-')
                || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label) !== 1
            ) {
                throw new InvalidArgumentException('Invalid SMTP hostname: ' . $hostname);
            }
        }

        return $ascii;
    }

    private function negotiateStartTls(): void
    {
        if (!$this->capabilities->supportsStartTls()) {
            throw new ConnectionException(
                'Server does not advertise STARTTLS',
                smtpCode: 454,
            );
        }

        $this->connection->write('STARTTLS');
        $this->connection->readResponse(220);

        if ($this->connection instanceof TcpSmtpConnection) {
            if (!$this->connection->startTls()) {
                throw new ConnectionException(
                    'TLS negotiation failed',
                    smtpCode: 454,
                );
            }
        }

        $this->debug->info('TLS negotiation successful');
    }

    private function checkRequiredExtensions(): void
    {
        foreach ($this->protocol->requiredExtensions() as $ext) {
            if (!$this->capabilities->supports($ext)) {
                throw new ConnectionException(
                    sprintf('Required extension %s not supported by server', $ext),
                );
            }
        }
    }

    private function authenticate(): void
    {
        $credentials = $this->config->credentials;
        $serverMethods = $this->capabilities->authMethods();
        $username = $credentials->username();

        if ($serverMethods === []) {
            throw new AuthenticationException('Server does not advertise AUTH');
        }

        $mechanismsTried = [];
        $lastException = null;
        foreach ($this->resolvedAuthenticators as $auth) {
            if (!$auth->supports($credentials) || !in_array($auth->mechanism(), $serverMethods, true)) {
                continue;
            }

            $mechanismsTried[] = $auth->mechanism();

            try {
                $auth->authenticate($this->connection, $credentials, $this->debug);

                $this->eventDispatcher->dispatch(new AuthenticationSucceeded(
                    'Authenticated as ' . $username,
                    ['mechanism' => $auth->mechanism(), 'username' => $username],
                ));

                return;
            } catch (SmtpException $e) {
                $lastException = $e;
            }
        }

        $this->eventDispatcher->dispatch(new AuthenticationFailed(
            'Authentication failed for ' . $username,
            ['mechanisms_tried' => $mechanismsTried, 'username' => $username],
        ));

        throw new AuthenticationException(
            'All authentication methods failed',
            previous: $lastException,
        );
    }

    /**
     * @return Authenticator[]
     */
    private function defaultAuthenticators(): array
    {
        $creds = $this->config->credentials;
        if ($creds === null) {
            return [];
        }

        $list = [];

        if ($creds instanceof Xoauth2Credentials) {
            $list[] = new Xoauth2Authenticator();
        }

        if ($creds instanceof PasswordCredentials) {
            $list[] = new CramAuthenticator('CRAM-SHA256');
            $list[] = new CramAuthenticator('CRAM-MD5');
            $list[] = new DigestMd5Authenticator($this->config->host);
            $list[] = new PlainAuthenticator();
            $list[] = new LoginAuthenticator();
        }

        return $list;
    }

    /**
     * @return resource  Filtered temp stream ready for sending.
     */
    private function prepareDataStream(mixed $data): mixed
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new SmtpException('Unable to allocate message stream');
        }

        stream_filter_register('horde.smtp.data', DataFilter::class);
        $dataFilter = stream_filter_append($stream, 'horde.smtp.data', STREAM_FILTER_WRITE);

        if (is_resource($data)) {
            while (!feof($data)) {
                $chunk = fread($data, 8192);
                if ($chunk === false) {
                    fclose($stream);
                    throw new SmtpException('Unable to read message stream');
                }
                if ($chunk !== '' && fwrite($stream, $chunk) === false) {
                    fclose($stream);
                    throw new SmtpException('Unable to buffer message stream');
                }
            }
        } elseif (fwrite($stream, (string) $data) === false) {
            fclose($stream);
            throw new SmtpException('Unable to buffer message data');
        }

        stream_filter_remove($dataFilter);

        return $stream;
    }

    private function detectBodyEncoding(mixed $stream): ?string
    {
        rewind($stream);

        stream_filter_register('horde.smtp.body', BodyFilter::class);
        $params = new stdClass();
        $bodyFilter = stream_filter_append($stream, 'horde.smtp.body', STREAM_FILTER_READ, $params);

        while (!feof($stream)) {
            fread($stream, 8192);
        }

        stream_filter_remove($bodyFilter);

        $body = $params->body ?? false;

        return $body === false ? null : $body;
    }

    private function buildMailFrom(
        string $from,
        int $size,
        ?string $bodyEncoding,
        bool $eai = false,
        ?DsnOptions $dsn = null,
    ): string
    {
        $cmd = 'MAIL FROM:<' . $from . '>';

        if ($this->capabilities->supports('SIZE')) {
            $cmd .= ' SIZE=' . $size;
        }

        if ($dsn !== null && ($parameters = $dsn->mailParameters()) !== '') {
            $cmd .= ' ' . $parameters;
        }

        if ($eai) {
            $cmd .= ' SMTPUTF8';
        }

        if ($bodyEncoding === 'binary') {
            if (!$this->capabilities->supportsBinaryMime()) {
                throw new SmtpException('Server does not support binary message data');
            }
            if (!$this->capabilities->supportsChunking()) {
                throw new SmtpException(
                    'Server does not support CHUNKING for binary message data',
                );
            }
            $cmd .= ' BODY=BINARYMIME';
        } elseif ($eai || $bodyEncoding === '8bit') {
            if ($this->capabilities->supports8BitMime()) {
                $cmd .= ' BODY=8BITMIME';
            } else {
                throw new SmtpException('Server does not support 8-bit message data');
            }
        }

        return $cmd;
    }

    /**
     * @param resource $stream
     */
    private function sendBdat(mixed $stream, int $totalSize, int $chunkSize): void
    {
        $remaining = $totalSize;
        while ($remaining > 0) {
            $c = min($chunkSize, $remaining);
            $remaining -= $c;

            $this->connection->write('BDAT ' . $c . ($remaining === 0 ? ' LAST' : ''));
            $this->connection->writeStream($stream, $c);

            if ($remaining > 0) {
                $this->connection->readResponse(250);
            }
        }
    }

    /**
     * @param resource $stream
     */
    private function sendData(mixed $stream): void
    {
        $this->connection->write('DATA');
        $this->connection->readResponse(354);

        $this->connection->writeStream($stream);
        $this->connection->write('.');
    }

    private function readSmtpDataResponse(
        array $recipients,
        ?DsnOptions $dsn,
    ): SendResult
    {
        $this->connection->readResponse(250);

        return new SendResult(array_fill_keys($recipients, true), $dsn);
    }

    /**
     * @param string[] $recipients
     */
    private function readLmtpDataResponse(
        array $recipients,
        ?DsnOptions $dsn,
    ): SendResult
    {
        $results = [];
        $anySuccess = false;

        foreach ($recipients as $addr) {
            try {
                $this->connection->readResponse(250);
                $results[$addr] = true;
                $anySuccess = true;
            } catch (SmtpException $e) {
                $results[$addr] = $e;
            }
        }

        if (!$anySuccess) {
            /** @var array<string, SmtpException> $failures */
            $failures = array_filter(
                $results,
                static fn (bool|SmtpException $result): bool => $result instanceof SmtpException,
            );
            throw $this->recipientsException(
                'Delivery to all recipients failed',
                $failures,
                $dsn,
            );
        }

        return new SendResult($results, $dsn);
    }

    /**
     * @param array<string, SmtpException> $failures
     */
    private function recipientsException(
        string $message,
        array $failures,
        ?DsnOptions $dsn = null,
    ): RecipientsException {
        $first = reset($failures);
        if (!$first instanceof SmtpException) {
            throw new SmtpException('Recipient failure details are unavailable');
        }

        return new RecipientsException(
            $message,
            smtpCode: $first->smtpCode,
            enhancedCode: $first->enhancedCode,
            previous: $first,
            recipients: array_keys($failures),
            failures: $failures,
            dsn: $dsn,
        );
    }

    /**
     * @param string[] $recipients
     */
    private function containsNonAscii(string $from, array $recipients): bool
    {
        if (preg_match('/[^\x00-\x7F]/', $from)) {
            return true;
        }

        foreach ($recipients as $addr) {
            if (preg_match('/[^\x00-\x7F]/', $addr)) {
                return true;
            }
        }

        return false;
    }

    private function lookup(string $command, string $query): SmtpResponse
    {
        $this->connect();

        $internationalized = preg_match('/[^\x00-\x7F]/', $query) === 1;
        if ($internationalized && !$this->capabilities->supportsInternationalized()) {
            throw new SmtpException(
                'Server does not support internationalized queries (SMTPUTF8)',
            );
        }

        $line = $command . ' ' . $query;
        if ($internationalized && $this->capabilities->supportsInternationalized()) {
            $line .= ' SMTPUTF8';
        }

        $this->connection->write($line);

        return $this->connection->readResponse([250, 252, 550]);
    }

    /**
     * RFC 6531 §3.2: UTF-8 headers require SMTPUTF8 yet UTF-8 body parts
     * alone do not. The message is held in a seekable stream.
     *
     * @param resource $stream
     */
    private function containsNonAsciiHeaders(mixed $stream): bool
    {
        rewind($stream);
        $data = stream_get_contents($stream);
        rewind($stream);

        if ($data === false) {
            throw new SmtpException('Unable to inspect message headers');
        }

        $separator = preg_match("/\r?\n\r?\n/", $data);
        if ($separator !== 1) {
            return false;
        }

        try {
            return MimeParser::validateStrict($data)->requiresSmtpUtf8();
        } catch (MimeException $e) {
            throw new SmtpException(
                'Invalid message headers: ' . $e->getMessage(),
                previous: $e,
            );
        }
    }
}
