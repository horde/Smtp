<?php

declare(strict_types=1);

/**
 * Copyright 2013-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Michael Slusarz <slusarz@horde.org>
 */

namespace Horde\Smtp;

use Horde\Mime\Dsn\DsnAddress;
use Horde\Mime\Dsn\DsnOptions;
use Horde\Mime\Dsn\SmtpRecipientResult;

/**
 * Result of a send operation.
 *
 * SMTP: All recipients succeed or the entire DATA fails.
 * LMTP: Each recipient has an individual success/failure status.
 */
final readonly class SendResult
{
    /**
     * @param array<string, true|SmtpException> $recipients
     */
    public function __construct(
        public array $recipients,
        public ?DsnOptions $dsn = null,
    ) {}

    public function allSuccessful(): bool
    {
        foreach ($this->recipients as $result) {
            if ($result !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]  Addresses that were accepted.
     */
    public function successful(): array
    {
        $out = [];
        foreach ($this->recipients as $address => $result) {
            if ($result === true) {
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * @return array<string, SmtpException> Failed addresses with their errors.
     */
    public function failed(): array
    {
        $out = [];
        foreach ($this->recipients as $address => $result) {
            if ($result instanceof SmtpException) {
                $out[$address] = $result;
            }
        }

        return $out;
    }

    /**
     * Convert each recipient's SMTP/LMTP outcomes to Mime DSN input models.
     *
     * Successful recipients use the standard 250/2.0.0 completion status.
     * Failed recipients must retain the protocol reply metadata.
     * A generic local error cannot be represented as a trustworthy DSN result.
     *
     * @return list<SmtpRecipientResult>
     */
    public function recipientResults(): array
    {
        $out = [];
        foreach ($this->recipients as $address => $result) {
            if ($result === true) {
                $out[] = new SmtpRecipientResult(
                    DsnAddress::fromMailbox($address),
                    250,
                    '2.0.0',
                    '',
                );
                continue;
            }

            if ($result->smtpCode === null || $result->enhancedCode === null) {
                throw new SmtpException(
                    'Recipient result for ' . $address
                    . ' does not contain an SMTP status',
                );
            }

            $out[] = new SmtpRecipientResult(
                DsnAddress::fromMailbox($address),
                $result->smtpCode,
                $result->enhancedCode,
                $result->getMessage(),
            );
        }

        return $out;
    }
}
