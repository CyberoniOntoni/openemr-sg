<?php

/**
 * Extension point for future CHAS/MediSave gateway adapters.
 *
 * Phase 3.0 ships NullClaimGateway only — no live MOH/CPF calls.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims\Gateway;

interface ClaimGatewayInterface
{
    /**
     * @return array{configured: bool, name: string, notes: string}
     */
    public function describe(): array;

    /**
     * @param array<string, mixed> $context
     * @return array{supported: bool, eligible: ?bool, raw: mixed, message: string}
     */
    public function checkEligibility(array $context): array;

    /**
     * @return array{supported: bool, external_ref: ?string, message: string}
     */
    public function submitClaim(int $claimId): array;
}
