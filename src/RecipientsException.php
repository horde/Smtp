<?php

declare(strict_types=1);

/**
 * Copyright 2014-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Ralf Lang <ralf.lang@horde.org>
 * @author Michael Slusarz <slusarz@horde.org>
 */

namespace Horde\Smtp;

use Horde\Mime\Dsn\DsnOptions;
use Throwable;

/**
 * Exception with details about which recipients failed.
 *
 * Each failed recipient's original exception is carried along
 */
class RecipientsException extends SmtpException
{
    /** @var string[] */
    public readonly array $recipients;

    /** @var array<string, SmtpException> */
    public readonly array $failures;

    /**
     * @param string[] $recipients  Failed recipient addresses.
     * @param array<string, SmtpException> $failures Each failed recipient's original exception.
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        ?int $smtpCode = null,
        ?string $enhancedCode = null,
        array $recipients = [],
        array $failures = [],
        public readonly ?DsnOptions $dsn = null,
    ) {
        parent::__construct($message, $code, $previous, $smtpCode, $enhancedCode);
        $this->recipients = $recipients;
        $this->failures = $failures;
    }
}
