<?php

namespace App\Modules\Returns\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\Models\SystemSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * ReturnLimitService — the supervisor refund-approval limit surface
 * (Session 5.4 — docs/19 §Session 5.4 deliverable 4, docs/19 §3.7
 * decision 7).
 *
 * The limit ("management-configured", BRD §11.3) lives in system_settings
 * key `returns.refund_approval_limit` (numeric string) with
 * config('nondon.refund_approval_limit', 5000) as the DEFAULT FALLBACK:
 *
 *  - READ: limit() — used by ReturnService's approve-side limit check and
 *    by SalesReturn::canBeApprovedBy() (the policy surface). Invalid or
 *    absent override → config fallback. NEVER a hard failure (decision 7:
 *    "invalid/absent → config fallback").
 *
 *  - WRITE: setLimit() — the admin writes the key through the settings
 *    surface (SystemSetting::setValue, whose Auditable trait lands
 *    `system_setting.update` rows). The admin settings UI hook lands in
 *    Session 5.5 (its deliverable 4); this service is the write surface
 *    the UI and any CLI/seeder path share. Authorization: system_settings
 *    manage authority — the same token the existing settings surface is
 *    gated by (system_settings.manage).
 *
 * Eligibility is NOT this service's business: the 7-day window and the
 * original-branch rule ALWAYS read the invoice's return_policy_snapshot
 * (the policy truth at sale time — BRD §11.1), never current config.
 * This service is ONLY the approval-limit knob.
 */
class ReturnLimitService
{
    /** The system_settings key (docs/19 §3.7 decision 7). */
    public const SETTING_KEY = 'returns.refund_approval_limit';

    /**
     * The effective supervisor refund-approval limit.
     *
     * Precedence: system_settings override (numeric) → config default
     * (`nondon.refund_approval_limit`, 5000). A non-numeric or negative
     * override is IGNORED (falls back to config) — a corrupted setting
     * must never brick the approval flow (decision 7: never a hard
     * failure); ReturnLimitTest pins the corrupted-value fallback.
     */
    public function limit(): float
    {
        $override = SystemSetting::getValue(self::SETTING_KEY);

        if ($override !== null && $override !== '' && is_numeric($override) && (float) $override >= 0) {
            return (float) $override;
        }

        return (float) config('nondon.refund_approval_limit', 5000);
    }

    /**
     * Admin write of the limit (the settings-surface write path).
     *
     * @param  float|null  $value  The new limit (null CLEARS the override —
     *                             the config default applies again). Negative
     *                             or non-finite values are rejected with a
     *                             named message (the 5.5 UI surfaces it).
     * @param  User  $admin  The writing admin (system_settings.manage —
     *                       the existing settings surface's token).
     *
     * @throws AuthorizationException when $admin lacks system_settings.manage
     * @throws ValidationException on a negative/non-numeric value
     */
    public function setLimit(?float $value, User $admin): void
    {
        if (! $admin->can('system_settings.manage')) {
            throw new AuthorizationException(
                __('Only an admin with settings authority can change the refund approval limit.')
            );
        }

        if ($value !== null && (! is_finite($value) || $value < 0)) {
            throw ValidationException::withMessages([
                'refund_approval_limit' => __('The refund approval limit must be a non-negative number.'),
            ]);
        }

        // SystemSetting::setValue upserts and audits (system_setting.create /
        // system_setting.update via the Auditable trait) — the admin write
        // is on the record. A null value clears the row (the config default
        // applies again — the documented on-screen fallback behavior).
        SystemSetting::setValue(self::SETTING_KEY, $value === null ? null : (string) $value);
    }
}
