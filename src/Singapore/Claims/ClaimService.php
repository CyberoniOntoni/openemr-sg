<?php

/**
 * SG scheme claim lifecycle (CHAS-first Phase 3.0).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Claims;

use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Singapore\Claims\Chas\CardTier;
use OpenEMR\Singapore\Claims\Chas\SubsidyEstimator;
use OpenEMR\Singapore\Claims\Chas\VisitClass;
use OpenEMR\Singapore\Pdpa\Consent\ConsentRepository;
use OpenEMR\Singapore\Pdpa\Consent\ConsentService;
use OpenEMR\Singapore\Pdpa\Consent\Purpose;
use OpenEMR\Singapore\Support\DbRow;
use RuntimeException;

final class ClaimService
{
    public function __construct(
        private readonly ClaimRepository $repository = new ClaimRepository(),
        private readonly ConsentRepository $consentRepository = new ConsentRepository()
    ) {
    }

    /**
     * @param array{
     *   pid:int|string,
     *   encounter:int|string,
     *   scheme_type:string,
     *   visit_date?:string,
     *   notes?:string,
     *   eligibility?:array{card_tier:string,is_pg?:bool|int,is_mg?:bool|int,notes?:string,card_last4?:string,staff_asserted_cap_ok?:bool|int},
     *   lines?:list<array{code?:string,description?:string,qty?:float|int,unit_amount?:float|int,billing_id?:int}>,
     *   total_charge?:float|int|string,
     *   scheme_amount?:float|int|string,
     *   patient_amount?:float|int|string,
     *   write_off?:float|int|string,
     *   visit_class?:string,
     *   created_by:int|string,
     *   supersedes_claim_id?:int|null
     * } $input
     * @return array{id:int, claim_no:string, status:string}
     */
    public function createDraft(array $input): array
    {
        $this->assertClaimsEnabled();
        $scheme = strtolower(trim((string) ($input['scheme_type'] ?? '')));
        if (!SchemeType::isCreatableInPhase30($scheme)) {
            throw new InvalidArgumentException(
                'Phase 3.0 only supports creating CHAS claims (scheme_type=chas)'
            );
        }
        $pid = $this->requirePositiveInt($input, 'pid');
        $encounter = $this->requireNonNegativeInt($input, 'encounter');
        $createdBy = $this->requireNonNegativeInt($input, 'created_by');
        $visitDate = $this->normalizeDate((string) ($input['visit_date'] ?? date('Y-m-d')));
        $visitClass = $this->optionalVisitClass($input['visit_class'] ?? null);
        $money = $this->resolveMoney($input, $visitClass, $input['eligibility']['card_tier'] ?? null);

        /** @var array{id:int, claim_no:string, status:string} */
        return QueryUtils::inTransaction(function () use (
            $pid,
            $encounter,
            $scheme,
            $visitDate,
            $visitClass,
            $money,
            $input,
            $createdBy
        ): array {
            $existing = $this->repository->findActiveByEncounterScheme($pid, $encounter, $scheme, true);
            if ($existing !== null) {
                throw new InvalidArgumentException(
                    'An active claim already exists for this patient, encounter, and scheme'
                );
            }

            $now = date('Y-m-d H:i:s');
            $claimNo = $this->repository->lockAndNextClaimNo();
            $eligibility = $this->normalizeEligibility($input['eligibility'] ?? null, $createdBy, $now);
            $lines = $this->normalizeLines($input['lines'] ?? []);

            $id = $this->repository->insertDraft(
                [
                    'claim_no' => $claimNo,
                    'pid' => $pid,
                    'encounter' => $encounter,
                    'scheme_type' => $scheme,
                    'visit_class' => $visitClass,
                    'visit_date' => $visitDate,
                    'status' => ClaimStatus::DRAFT,
                    'total_charge' => $money['total'],
                    'scheme_amount' => $money['scheme'],
                    'patient_amount' => $money['patient'],
                    'write_off' => $money['write_off'],
                    'suggested_scheme_amount' => $money['suggested'],
                    'subsidy_override_reason' => $money['override_reason'],
                    'diagnosis_notes' => $this->optionalText($input['notes'] ?? null, 255),
                    'supersedes_claim_id' => isset($input['supersedes_claim_id'])
                        ? (int) $input['supersedes_claim_id'] : null,
                    'created_by' => $createdBy,
                    'created_at' => $now,
                    'updated_by' => $createdBy,
                    'updated_at' => $now,
                ],
                $eligibility,
                $lines
            );

            $this->repository->appendStatusLog($id, null, ClaimStatus::DRAFT, $createdBy, 'Claim created');

            return [
                'id' => $id,
                'claim_no' => $claimNo,
                'status' => ClaimStatus::DRAFT,
            ];
        });
    }

    /**
     * @param array<string, mixed> $input
     */
    public function updateDraft(int $claimId, array $input, int $userId): void
    {
        $this->assertClaimsEnabled();
        $claim = $this->requireClaim($claimId);
        if (($claim['status'] ?? '') !== ClaimStatus::DRAFT) {
            throw new InvalidArgumentException('Only draft claims can be updated');
        }
        if ($this->hasLinkedReceipt($claim)) {
            throw new InvalidArgumentException(
                'Money fields are read-only while a patient receipt is linked; clear settlement first'
            );
        }

        $visitDate = $this->normalizeDate(
            (string) ($input['visit_date'] ?? $claim['visit_date'] ?? date('Y-m-d'))
        );
        $visitClass = $this->optionalVisitClass(
            $input['visit_class'] ?? $claim['visit_class'] ?? null
        );
        $eligIn = $input['eligibility'] ?? null;
        $cardTier = is_array($eligIn)
            ? ($eligIn['card_tier'] ?? null)
            : (($claim['eligibility']['card_tier'] ?? null));

        $merged = [
            'total_charge' => $input['total_charge'] ?? $claim['total_charge'],
            'scheme_amount' => $input['scheme_amount'] ?? $claim['scheme_amount'],
            'patient_amount' => $input['patient_amount'] ?? $claim['patient_amount'],
            'write_off' => $input['write_off'] ?? $claim['write_off'] ?? 0,
            'subsidy_override_reason' => $input['subsidy_override_reason']
                ?? $claim['subsidy_override_reason'] ?? null,
        ];
        $money = $this->resolveMoney($merged, $visitClass, is_string($cardTier) ? $cardTier : null);
        $now = date('Y-m-d H:i:s');
        $eligibility = is_array($eligIn)
            ? $this->normalizeEligibility($eligIn, $userId, $now)
            : null;
        $lines = array_key_exists('lines', $input)
            ? $this->normalizeLines($input['lines'] ?? [])
            : ($claim['lines'] ?? []);

        QueryUtils::inTransaction(function () use (
            $claimId,
            $visitClass,
            $visitDate,
            $money,
            $input,
            $claim,
            $userId,
            $now,
            $eligibility,
            $lines
        ): void {
            $this->repository->updateDraft(
                $claimId,
                [
                    'visit_class' => $visitClass,
                    'visit_date' => $visitDate,
                    'total_charge' => $money['total'],
                    'scheme_amount' => $money['scheme'],
                    'patient_amount' => $money['patient'],
                    'write_off' => $money['write_off'],
                    'suggested_scheme_amount' => $money['suggested'],
                    'subsidy_override_reason' => $money['override_reason'],
                    'diagnosis_notes' => array_key_exists('notes', $input)
                        ? $this->optionalText($input['notes'], 255)
                        : ($claim['diagnosis_notes'] ?? null),
                    'updated_by' => $userId,
                    'updated_at' => $now,
                ],
                $eligibility,
                is_array($lines) ? $lines : []
            );
        });
    }

    /**
     * @return array{warnings: list<string>}
     */
    public function finalize(int $claimId, int $userId): array
    {
        $this->assertClaimsEnabled();
        $warnings = [];

        /** @var array{warnings: list<string>} */
        return QueryUtils::inTransaction(function () use ($claimId, $userId, &$warnings): array {
            $claim = $this->requireClaim($claimId);
            if (($claim['status'] ?? '') !== ClaimStatus::DRAFT) {
                throw new InvalidArgumentException('Only draft claims can be finalized');
            }

            MoneySplit::normalize(
                (float) $claim['total_charge'],
                (float) $claim['scheme_amount'],
                (float) $claim['patient_amount'],
                (float) ($claim['write_off'] ?? 0)
            );

            $elig = $claim['eligibility'] ?? null;
            if (!is_array($elig) || DbRow::str($elig['card_tier'] ?? null) === '') {
                throw new InvalidArgumentException('Eligibility snapshot (card tier) is required to finalize');
            }
            if (($claim['scheme_type'] ?? '') === SchemeType::CHAS) {
                $vc = DbRow::str($claim['visit_class'] ?? null);
                if ($vc === '' || !VisitClass::isValid($vc)) {
                    throw new InvalidArgumentException('visit_class is required for CHAS finalize');
                }
            }

            $strict = $this->repository->getSetting('claims_strict_subsidy_override', '0') === '1';
            $suggested = $claim['suggested_scheme_amount'] ?? null;
            if (
                $strict
                && $suggested !== null
                && $suggested !== ''
                && abs((float) $suggested - (float) $claim['scheme_amount']) > 0.009
            ) {
                $reason = trim(DbRow::str($claim['subsidy_override_reason'] ?? null));
                if ($reason === '') {
                    throw new InvalidArgumentException(
                        'subsidy_override_reason is required when scheme amount differs from suggestion'
                    );
                }
            }

            $consentWarning = $this->checkBillingAdminConsent((int) $claim['pid']);
            if ($consentWarning !== null) {
                $mode = $this->repository->consentMode();
                if ($mode === 2) {
                    throw new InvalidArgumentException($consentWarning);
                }
                if ($mode === 1) {
                    $warnings[] = $consentWarning;
                }
            }

            $from = ClaimStatus::DRAFT;
            $to = ClaimStatus::READY;
            ClaimStatus::assertCanTransition($from, $to);
            $this->repository->setStatus($claimId, $to, $userId);
            $this->repository->appendStatusLog($claimId, $from, $to, $userId, 'Finalized');

            return ['warnings' => $warnings];
        });
    }

    public function transition(int $claimId, string $toStatus, int $userId, string $notes = ''): void
    {
        $this->assertClaimsEnabled();
        $toStatus = strtolower(trim($toStatus));
        if (!ClaimStatus::isValid($toStatus)) {
            throw new InvalidArgumentException('Invalid target status');
        }

        QueryUtils::inTransaction(function () use ($claimId, $toStatus, $userId, $notes): void {
            $claim = $this->requireClaim($claimId);
            $from = (string) $claim['status'];
            ClaimStatus::assertCanTransition($from, $toStatus);
            $this->repository->setStatus($claimId, $toStatus, $userId);
            $this->repository->appendStatusLog($claimId, $from, $toStatus, $userId, $notes);
        });
    }

    public function recordSchemeReceipt(
        int $claimId,
        float $receivedAmount,
        int $userId,
        string $notes = '',
        bool $markRejected = false
    ): void {
        $this->assertClaimsEnabled();
        $receivedAmount = MoneySplit::roundMoney($receivedAmount);
        if ($receivedAmount < 0) {
            throw new InvalidArgumentException('received amount must be non-negative');
        }

        QueryUtils::inTransaction(function () use (
            $claimId,
            $receivedAmount,
            $userId,
            $notes,
            $markRejected
        ): void {
            $claim = $this->requireClaim($claimId);
            $from = (string) $claim['status'];
            if (!in_array($from, [ClaimStatus::SUBMITTED, ClaimStatus::PARTIALLY_PAID], true)) {
                throw new InvalidArgumentException(
                    'Scheme recon only allowed from submitted or partially_paid'
                );
            }
            $schemeAmount = (float) $claim['scheme_amount'];
            $to = ClaimStatus::fromSchemeReceived($receivedAmount, $schemeAmount, $markRejected);
            if ($to === ClaimStatus::REJECTED && !$markRejected && $receivedAmount > 0) {
                // partial path already handled; reject only if markRejected or zero
            }
            ClaimStatus::assertCanTransition($from, $to);
            $this->repository->setSchemeRecon(
                $claimId,
                [
                    'scheme_received_amount' => $receivedAmount,
                    'scheme_recon_notes' => $notes !== '' ? $notes : null,
                    'scheme_settled_at' => date('Y-m-d H:i:s'),
                    'status' => $to,
                ],
                $userId
            );
            $this->repository->appendStatusLog(
                $claimId,
                $from,
                $to,
                $userId,
                $notes !== '' ? $notes : ('Scheme received ' . $receivedAmount)
            );
        });
    }

    public function void(int $claimId, int $userId, string $reason): void
    {
        $this->assertClaimsEnabled();
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('void reason is required');
        }

        QueryUtils::inTransaction(function () use ($claimId, $userId, $reason): void {
            $claim = $this->requireClaim($claimId);
            $from = (string) $claim['status'];
            ClaimStatus::assertCanTransition($from, ClaimStatus::VOID);
            $this->repository->setVoid($claimId, $reason, $userId);
            $this->repository->appendStatusLog($claimId, $from, ClaimStatus::VOID, $userId, $reason);
        });
    }

    public function adminReopen(int $claimId, int $userId, string $reason): void
    {
        $this->assertClaimsEnabled();
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('reopen reason is required');
        }

        QueryUtils::inTransaction(function () use ($claimId, $userId, $reason): void {
            $claim = $this->requireClaim($claimId);
            $from = (string) $claim['status'];
            if ($from === ClaimStatus::DRAFT) {
                throw new InvalidArgumentException('Claim is already draft');
            }
            if ($from === ClaimStatus::VOID) {
                throw new InvalidArgumentException('Void claims cannot be reopened; create a new claim');
            }
            // Admin path: allow reopen from non-draft non-void without normal FSM
            $this->repository->setStatus($claimId, ClaimStatus::DRAFT, $userId);
            $this->repository->appendStatusLog(
                $claimId,
                $from,
                ClaimStatus::DRAFT,
                $userId,
                'Admin reopen: ' . $reason
            );
        });
    }

    public function clearPatientSettlement(int $claimId, int $userId, string $reason): void
    {
        $this->assertClaimsEnabled();
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('clear settlement reason is required');
        }

        QueryUtils::inTransaction(function () use ($claimId, $userId, $reason): void {
            $claim = $this->requireClaim($claimId);
            $prior = $claim['patient_receipt_id'] ?? null;
            if ($prior === null || $prior === '' || (int) $prior < 1) {
                throw new InvalidArgumentException('Claim has no patient settlement to clear');
            }
            $this->repository->setPatientSettlement($claimId, null, null, $userId);
            $this->repository->appendStatusLog(
                $claimId,
                (string) $claim['status'],
                (string) $claim['status'],
                $userId,
                'cleared settlement; prior_receipt_id=' . (int) $prior . '; ' . $reason
            );
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $claimId): ?array
    {
        return $this->repository->getById($claimId);
    }

    /**
     * Suggest subsidy from CHAS rate table (advisory).
     *
     * @return array{suggested: float, max_per_visit: ?float, reason: string}
     */
    public function suggestChasSubsidy(string $cardTier, string $visitClass, float $chargeTotal): array
    {
        return SubsidyEstimator::estimate(
            $cardTier,
            $visitClass,
            $chargeTotal,
            $this->repository->listChasRates()
        );
    }

    private function assertClaimsEnabled(): void
    {
        if (!$this->repository->claimsEnabled()) {
            throw new RuntimeException('Scheme claims are disabled (claims_enabled=0)');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireClaim(int $claimId): array
    {
        if ($claimId < 1) {
            throw new InvalidArgumentException('claim id must be positive');
        }
        $claim = $this->repository->getById($claimId);
        if ($claim === null) {
            throw new InvalidArgumentException('Claim not found');
        }
        return $claim;
    }

    /**
     * @param array<string, mixed> $claim
     */
    private function hasLinkedReceipt(array $claim): bool
    {
        $rid = $claim['patient_receipt_id'] ?? null;
        return $rid !== null && $rid !== '' && (int) $rid > 0;
    }

    private function checkBillingAdminConsent(int $pid): ?string
    {
        if ($pid < 1) {
            return 'Patient id required for consent check';
        }
        try {
            $events = $this->consentRepository->listEvents($pid);
        } catch (\Throwable) {
            return 'Unable to load consent events for billing_admin check';
        }
        if (ConsentService::isGranted($events, Purpose::BILLING_ADMIN)) {
            return null;
        }
        return 'No active billing_admin consent grant for this patient';
    }

    /**
     * @param array<string, mixed> $input
     * @return array{total: float, scheme: float, patient: float, write_off: float, suggested: ?float, override_reason: ?string}
     */
    private function resolveMoney(array $input, ?string $visitClass, ?string $cardTier): array
    {
        $total = isset($input['total_charge']) ? (float) $input['total_charge'] : 0.0;
        $scheme = isset($input['scheme_amount']) ? (float) $input['scheme_amount'] : 0.0;
        $writeOff = isset($input['write_off']) ? (float) $input['write_off'] : 0.0;
        $suggested = null;
        $override = $this->optionalText($input['subsidy_override_reason'] ?? null, 2000);

        if (
            $cardTier !== null
            && $cardTier !== ''
            && $visitClass !== null
            && VisitClass::isValid($visitClass)
            && CardTier::isValid($cardTier)
        ) {
            $est = SubsidyEstimator::estimate(
                $cardTier,
                $visitClass,
                $total,
                $this->repository->listChasRates()
            );
            $suggested = $est['suggested'];
            if (!isset($input['scheme_amount']) && $total > 0) {
                $scheme = $est['suggested'];
            }
        }

        if (isset($input['patient_amount'])) {
            $patient = (float) $input['patient_amount'];
        } else {
            $patient = MoneySplit::patientFromTotalAndScheme($total, $scheme, $writeOff);
        }

        $norm = MoneySplit::normalize($total, $scheme, $patient, $writeOff);
        return [
            'total' => $norm['total'],
            'scheme' => $norm['scheme'],
            'patient' => $norm['patient'],
            'write_off' => $norm['write_off'],
            'suggested' => $suggested,
            'override_reason' => $override,
        ];
    }

    /**
     * @param array<string, mixed>|null $eligibility
     * @return array<string, mixed>|null
     */
    private function normalizeEligibility(?array $eligibility, int $userId, string $now): ?array
    {
        if ($eligibility === null) {
            return null;
        }
        $tier = strtolower(trim((string) ($eligibility['card_tier'] ?? 'unknown')));
        if (!CardTier::isValid($tier)) {
            throw new InvalidArgumentException('Invalid card_tier');
        }
        return [
            'card_tier' => $tier,
            'is_pg' => !empty($eligibility['is_pg']) || $tier === CardTier::PG ? 1 : 0,
            'is_mg' => !empty($eligibility['is_mg']) || $tier === CardTier::MG ? 1 : 0,
            'card_last4' => $this->optionalText($eligibility['card_last4'] ?? null, 8),
            'staff_asserted_cap_ok' => !empty($eligibility['staff_asserted_cap_ok']) ? 1 : 0,
            'staff_remaining_cap_notes' => $this->optionalText(
                $eligibility['notes'] ?? $eligibility['staff_remaining_cap_notes'] ?? null,
                2000
            ),
            'snapshot_json' => null,
            'captured_by' => $userId,
            'captured_at' => $now,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function normalizeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $out[] = [
                'code' => isset($line['code']) ? (string) $line['code'] : null,
                'description' => (string) ($line['description'] ?? ''),
                'qty' => (float) ($line['qty'] ?? 1),
                'unit_amount' => (float) ($line['unit_amount'] ?? 0),
                'billing_id' => isset($line['billing_id']) ? (int) $line['billing_id'] : null,
            ];
        }
        return $out;
    }

    private function optionalVisitClass(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $v = strtolower(trim((string) $raw));
        if (!VisitClass::isValid($v)) {
            throw new InvalidArgumentException('Invalid visit_class');
        }
        return $v;
    }

    private function normalizeDate(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            throw new InvalidArgumentException('visit_date must be Y-m-d');
        }
        return $raw;
    }

    private function optionalText(mixed $raw, int $maxLen): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        if (strlen($s) > $maxLen) {
            throw new InvalidArgumentException('Text field exceeds maximum length');
        }
        return $s;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requirePositiveInt(array $input, string $key): int
    {
        if (!isset($input[$key]) || !is_numeric($input[$key]) || (int) $input[$key] < 1) {
            throw new InvalidArgumentException("{$key} must be a positive integer");
        }
        return (int) $input[$key];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function requireNonNegativeInt(array $input, string $key): int
    {
        if (!isset($input[$key]) || !is_numeric($input[$key]) || (int) $input[$key] < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer");
        }
        return (int) $input[$key];
    }
}
