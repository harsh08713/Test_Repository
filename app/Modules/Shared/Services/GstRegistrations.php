<?php

namespace App\Modules\Shared\Services;

use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Rules\Gstin;

/**
 * Which GST registration a branch supplies under — the one place the answer is worked out. Quotations, sales orders, tenders, the e-invoice and
 * e-way bill files and the printed documents all ask it.
 *
 * GST is registered **per state**: a business registers in every state it has a place of business in, and a supply from that place is made under that
 * registration — its GSTIN on the document, and the tax split by comparing *its* state with the place of supply (CGST + SGST within the state, IGST
 * between states). So:
 *
 *  - a branch with **its own GSTIN** supplies under it;
 *  - a branch without one supplies under the **company's GSTIN**, but only when it is in that registration's state (a branch with no state set is taken
 *    to be in the company's state, as before);
 *  - a branch in **another state with no GSTIN of its own** has no registration: nothing taxed may be priced there until its GSTIN is entered on the branch.
 *    That is a problem the person is told about, never a guess (a Gujarat GSTIN charging Maharashtra's CGST + SGST is refused by the e-invoice portal and
 *    cannot be filed in a return);
 *  - a company with **no GSTIN at all** (not registered, or not entered yet) keeps the old behaviour: the branch's (else the company's) state, no GSTIN.
 *
 * Reads branches and companies without the tenant scopes (a document is often printed or checked for someone in another branch) and changes nothing.
 */
final class GstRegistrations
{
    /**
     * @return array{gstin: string|null, state_code: string, problem: string|null} state_code is '' when nobody knows the branch's state
     */
    public function forBranch(Location|int $branch): array
    {
        $branch = $branch instanceof Location ? $branch : Location::withoutGlobalScopes(Tenancy::SCOPES)->find($branch);

        if ($branch === null) {
            return ['gstin' => null, 'state_code' => '', 'problem' => 'The branch does not exist.'];
        }

        $own = Gstin::normalise($branch->gstin);

        if ($own !== '') {
            return ['gstin' => $own, 'state_code' => Gstin::stateCode($own), 'problem' => null];
        }

        $company = Company::withoutGlobalScopes(Tenancy::SCOPES)->find($branch->company_id);
        $state = trim((string) ($branch->state_code ?: $company?->state_code));
        $companyGstin = Gstin::normalise($company?->gstin);

        if ($companyGstin === '' || ! Gstin::hasValidFormat($companyGstin)) {
            return ['gstin' => null, 'state_code' => $state, 'problem' => null];   // not registered (or not entered): as before
        }

        $registered = Gstin::stateCode($companyGstin);

        if ($state === '') {
            return ['gstin' => null, 'state_code' => '', 'problem' => null];        // the caller says the branch has no state
        }

        if ($state === $registered) {
            return ['gstin' => $companyGstin, 'state_code' => $registered, 'problem' => null];
        }

        return ['gstin' => null, 'state_code' => $state, 'problem' => "The {$branch->name} branch is in GST state {$state}, but the company's GSTIN {$companyGstin} is registered in state {$registered}. "
            .'A branch in another state supplies under its own GST registration: enter that GSTIN on the branch (Masters → Branches) before pricing anything there.'];
    }

    /**
     * Why a GSTIN typed for a branch cannot be saved, or null. It must be a real GSTIN (check character), of the branch's own state, and of the company's PAN
     * (every GSTIN of one business carries the same PAN) when the company's PAN is known.
     */
    public function problemWithBranchGstin(string $gstin, ?string $branchStateCode, Company $company): ?string
    {
        $gstin = Gstin::normalise($gstin);

        if (! Gstin::isValid($gstin)) {
            return 'This is not a valid GSTIN (15 characters with a correct check character, e.g. 27AAAAA0000A1Z5).';
        }

        $state = trim((string) $branchStateCode);

        if ($state === '') {
            return 'Choose the branch’s state first: a GSTIN belongs to one state.';
        }

        if (Gstin::stateCode($gstin) !== $state) {
            return 'This GSTIN is registered in state '.Gstin::stateCode($gstin).', but the branch is in state '.$state.'. A branch uses the registration of its own state.';
        }

        $pan = strtoupper(trim((string) ($company->pan ?: (Gstin::hasValidFormat((string) $company->gstin) ? Gstin::pan((string) $company->gstin) : ''))));

        if ($pan !== '' && Gstin::pan($gstin) !== $pan) {
            return 'This GSTIN carries the PAN '.Gstin::pan($gstin).", but the company's PAN is {$pan}: every GSTIN of one business carries the same PAN.";
        }

        return null;
    }
}
