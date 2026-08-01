<?php

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Breach;

final class BreachChecklist
{
    /** @return array<string, string> */
    public static function items(): array
    {
        return [
            'contain_leak' => 'Contain / stop ongoing leak',
            'preserve_evidence' => 'Preserve logs and evidence',
            'identify_categories' => 'Identify personal data categories',
            'estimate_individuals' => 'Estimate number of individuals',
            'assess_significant_harm' => 'Assess risk of significant harm',
            'decide_pdpc_notify' => 'Decide whether PDPC notification required',
            'decide_individual_notify' => 'Decide whether individual notification required',
            'record_decision_time' => 'Record decision date/time',
            'assign_lead' => 'Assign incident lead',
            'plan_remediation' => 'Plan remediation / lessons',
        ];
    }
}
