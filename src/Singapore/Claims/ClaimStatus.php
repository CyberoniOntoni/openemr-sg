<?php

/**
 * Claim status machine for SG scheme claims.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

use InvalidArgumentException;

final class ClaimStatus
{
    public const DRAFT = 'draft';
    public const READY = 'ready';
    public const EXPORTED = 'exported';
    public const SUBMITTED = 'submitted';
    public const PAID = 'paid';
    public const PARTIALLY_PAID = 'partially_paid';
    public const REJECTED = 'rejected';
    public const VOID = 'void';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::DRAFT,
            self::READY,
            self::EXPORTED,
            self::SUBMITTED,
            self::PAID,
            self::PARTIALLY_PAID,
            self::REJECTED,
            self::VOID,
        ];
    }

    public static function isValid(string $status): bool
    {
        return in_array($status, self::all(), true);
    }

    /**
     * Normal-user transitions (not admin reopen).
     *
     * @return list<string>
     */
    public static function allowedTransitions(string $from): array
    {
        return match ($from) {
            self::DRAFT => [self::READY, self::VOID],
            self::READY => [self::EXPORTED, self::DRAFT, self::VOID],
            self::EXPORTED => [self::SUBMITTED, self::READY, self::VOID],
            self::SUBMITTED => [self::PAID, self::PARTIALLY_PAID, self::REJECTED, self::VOID],
            self::PARTIALLY_PAID => [self::PAID, self::VOID],
            self::PAID, self::REJECTED, self::VOID => [],
            default => [],
        };
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::allowedTransitions($from), true);
    }

    public static function assertCanTransition(string $from, string $to): void
    {
        if (!self::canTransition($from, $to)) {
            throw new InvalidArgumentException(
                "Invalid claim status transition from {$from} to {$to}"
            );
        }
    }

    /**
     * Statuses that count as "active" for uniqueness (non-void).
     */
    public static function isActive(string $status): bool
    {
        return $status !== self::VOID;
    }

    public static function isTerminal(string $status): bool
    {
        return in_array($status, [self::PAID, self::REJECTED, self::VOID], true);
    }

    /**
     * Derive recon status from received vs expected scheme amount.
     */
    public static function fromSchemeReceived(
        float $received,
        float $schemeAmount,
        bool $markRejected = false
    ): string {
        if ($markRejected || $received <= 0.0) {
            return self::REJECTED;
        }
        if ($received + 0.01 < $schemeAmount) {
            return self::PARTIALLY_PAID;
        }
        return self::PAID;
    }
}
