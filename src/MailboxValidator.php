<?php

/**
 * Copyright 2025-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author Ralf Lang <ralf.lang@ralf-lang.de>
 */

declare(strict_types=1);

namespace Horde\Smtp;

use Horde\Idna\Exception as IdnaException;
use Horde\Idna\Idna;
use InvalidArgumentException;

/**
 * Various utility methods to validate SMTP envelope mailbox syntax including RFC 6531 UTF-8 extensions.
 */
final class MailboxValidator
{
    private static ?Idna $idna = null;

    public static function assertValid(string $address, string $label): void
    {
        if (!self::isValid($address)) {
            throw new InvalidArgumentException(
                sprintf('Invalid %s mailbox: %s', $label, $address),
            );
        }
    }

    public static function isValid(string $address): bool
    {
        if (
            $address === ''
            || strlen($address) > 254
            || preg_match('//u', $address) !== 1
            || preg_match('/[\x00\r\n]/', $address) === 1
        ) {
            return false;
        }

        $parts = self::splitAddress($address);
        if ($parts === false) {
            return false;
        }

        [$localPart, $domain] = $parts;

        return strlen($localPart) <= 64
            && self::isValidLocalPart($localPart)
            && self::isValidDomain($domain);
    }

    /**
     * @return array{string, string}|false
     */
    private static function splitAddress(string $address): array|false
    {
        $quoted = false;
        $escaped = false;
        $at = null;
        $length = strlen($address);

        for ($i = 0; $i < $length; ++$i) {
            $character = $address[$i];

            if ($escaped) {
                $escaped = false;
                continue;
            }

            if ($quoted && $character === '\\') {
                $escaped = true;
                continue;
            }

            if ($character === '"') {
                $quoted = !$quoted;
                continue;
            }

            if (!$quoted && $character === '@') {
                if ($at !== null) {
                    return false;
                }
                $at = $i;
            }
        }

        if ($quoted || $escaped || $at === null || $at === 0 || $at === $length - 1) {
            return false;
        }

        return [
            substr($address, 0, $at),
            substr($address, $at + 1),
        ];
    }

    private static function isValidLocalPart(string $localPart): bool
    {
        if ($localPart[0] === '"') {
            return self::isValidQuotedLocalPart($localPart);
        }

        $atoms = explode('.', $localPart);
        foreach ($atoms as $atom) {
            if ($atom === '' || !self::isValidAtom($atom)) {
                return false;
            }
        }

        return true;
    }

    private static function isValidQuotedLocalPart(string $localPart): bool
    {
        if (strlen($localPart) < 2 || !str_ends_with($localPart, '"')) {
            return false;
        }

        $inner = substr($localPart, 1, -1);
        $length = strlen($inner);

        for ($i = 0; $i < $length; ++$i) {
            $character = $inner[$i];
            $ord = ord($character);

            if ($character === '\\') {
                if (++$i === $length) {
                    return false;
                }

                $escaped = ord($inner[$i]);
                if ($escaped === 0 || $escaped === 10 || $escaped === 13 || $escaped > 127) {
                    return false;
                }
                continue;
            }

            if ($character === '"' || ($ord < 32 && $ord !== 32) || $ord === 127) {
                return false;
            }
        }

        return true;
    }

    private static function isValidAtom(string $atom): bool
    {
        preg_match_all('/./us', $atom, $matches);

        foreach ($matches[0] as $character) {
            if (strlen($character) > 1) {
                continue;
            }

            if (!str_contains("!#$%&'*+-/=?^_`{|}~", $character)) {
                $ord = ord($character);
                if ($ord < 48 || ($ord > 57 && $ord < 65) || ($ord > 90 && $ord < 97) || $ord > 122) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isValidDomain(string $domain): bool
    {
        if (str_starts_with($domain, '[')) {
            return self::isValidDomainLiteral($domain);
        }

        if (strlen($domain) > 255 || str_contains($domain, '@')) {
            return false;
        }

        foreach (explode('.', $domain) as $label) {
            if (
                $label === ''
                || strlen($label) > 63
                || str_starts_with($label, '-')
                || str_ends_with($label, '-')
                || !self::isValidDomainLabel($label)
            ) {
                return false;
            }
        }

        try {
            self::$idna ??= Idna::create();
            self::$idna->encode($domain);
        } catch (IdnaException) {
            return false;
        }

        return true;
    }

    private static function isValidDomainLiteral(string $domain): bool
    {
        if (!str_ends_with($domain, ']')) {
            return false;
        }

        $literal = substr($domain, 1, -1);
        if (str_starts_with($literal, 'IPv6:')) {
            return filter_var(substr($literal, 5), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private static function isValidDomainLabel(string $label): bool
    {
        if (preg_match('/[\p{C}\p{Z}]/u', $label) === 1) {
            return false;
        }

        preg_match_all('/./us', $label, $matches);
        $hasNonAscii = false;

        foreach ($matches[0] as $character) {
            if (strlen($character) > 1) {
                $hasNonAscii = true;
                continue;
            }

            $ord = ord($character);
            if (
                ($ord >= 48 && $ord <= 57)
                || ($ord >= 65 && $ord <= 90)
                || ($ord >= 97 && $ord <= 122)
                || $character === '-'
            ) {
                continue;
            }

            return false;
        }

        return $hasNonAscii || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label) === 1;
    }
}
