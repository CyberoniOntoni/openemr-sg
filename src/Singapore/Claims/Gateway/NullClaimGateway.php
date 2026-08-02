<?php

/**
 * Default gateway: staff export + external portal re-entry only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims\Gateway;

final class NullClaimGateway implements ClaimGatewayInterface
{
    public function describe(): array
    {
        return [
            'configured' => false,
            'name' => 'none',
            'notes' => 'No claim gateway configured. Use claim register export and external portal re-entry.',
        ];
    }

    public function checkEligibility(array $context): array
    {
        return [
            'supported' => false,
            'eligible' => null,
            'raw' => null,
            'message' => 'Live eligibility is not configured. Staff-asserted snapshot only.',
        ];
    }

    public function submitClaim(int $claimId): array
    {
        return [
            'supported' => false,
            'external_ref' => null,
            'message' => 'Remote submit is not configured. Mark submitted after external portal entry.',
        ];
    }
}
