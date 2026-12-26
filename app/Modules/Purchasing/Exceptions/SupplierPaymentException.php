<?php

namespace App\Modules\Purchasing\Exceptions;

use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\Models\SupplierPayment;
use RuntimeException;

/**
 * Thrown by SupplierPaymentService when a WF-23 action violates the payment
 * document's rules (docs/23 §Session 6.6, §3.7 decisions 10-11, ADR-030).
 * TYPED (the CashHandoverException convention): the UI session (6.8) renders
 * failures from the type, not from string matching.
 *
 * Error shapes:
 *
 *  - unauthorized              — the actor lacks `supplier.payment.record`
 *                              (admin ONLY — payments are made by the Main
 *                              Branch Admin, the physical money leaves Main).
 *  - invalid_amount            — the amount must be NON-ZERO (the amount <>
 *                              0 CHECK's app-side mirror); the SIGN decides
 *                              the kind (positive payment / negative credit
 *                              note).
 *  - unknown_method / method_inactive / reference_required — the rail is
 *                              validated against the POS payment_methods
 *                              catalog (the name, its active flag, its
 *                              requires_reference rule).
 *  - invalid_payment_date / future_payment_date / no_fiscal_year — the
 *                              business date rules (FY-scoped numbering).
 *  - purchase_supplier_mismatch — a linked purchase must belong to the paid
 *                              supplier.
 *  - damage_report_mismatch    — a damage_report link is a CREDIT NOTE's
 *                              linkage (a positive payment carries none) and
 *                              must exist.
 *  - not_draft                 — only a DRAFT payment confirms (re-confirm and
 *                              confirm-after-reverse refused by name).
 *  - not_confirmed             — only a CONFIRMED payment reverses.
 *  - reversal_reason_required — the correction's mandatory reason (WF-23
 *                              step 9).
 *  - main_account_missing      — the Main Branch has no cash account to
 *                              debit (seeded by the 5.4 hand-off).
 */
class SupplierPaymentException extends RuntimeException
{
    public static function unauthorized(User $actor): self
    {
        return new self(sprintf(
            'Supplier payment refused: user #%d (%s) lacks the supplier.payment.record permission — '
            .'payments are recorded, confirmed and reversed by the Main Branch Admin ONLY '
            .'(WF-23 participant; docs/23 §3.5).',
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    public static function invalidAmount(float $amount): self
    {
        return new self(sprintf(
            'Supplier payment refused: the amount %s is ZERO — a payment moves a non-zero amount; '
            .'the SIGN decides the kind (positive = payment, negative = credit note — decision 11).',
            number_format($amount, 2)
        ));
    }

    public static function unknownMethod(string $method): self
    {
        return new self(sprintf(
            'Supplier payment refused: payment method "%s" is not in the payment methods catalog '
            .'(cash, bkash, nagad, bank_transfer, card).',
            $method
        ));
    }

    public static function methodInactive(string $method): self
    {
        return new self(sprintf(
            'Supplier payment refused: payment method "%s" is deactivated (soft-deactivated methods '
            .'stay resolvable for history; a NEW payment needs an active rail).',
            $method
        ));
    }

    public static function referenceRequired(string $method): self
    {
        return new self(sprintf(
            'Supplier payment refused: payment method "%s" requires a reference number (the '
            .'transaction id / bank slip).',
            $method
        ));
    }

    public static function invalidPaymentDate(string $date): self
    {
        return new self(sprintf(
            'Supplier payment refused: "%s" is not a real calendar day (Y-m-d expected — 2026-02-31 '
            .'overflows and is refused as well).',
            $date
        ));
    }

    public static function futurePaymentDate(string $date): self
    {
        return new self(sprintf(
            'Supplier payment refused: %s has not happened yet — a payment is booked on the day it '
            .'was made or earlier, in application time (%s). Today is %s.',
            $date,
            config('app.timezone'),
            now()->toDateString()
        ));
    }

    public static function noFiscalYear(string $date): self
    {
        return new self(sprintf(
            'Supplier payment refused: no fiscal year covers %s — the payment number is FY-scoped by '
            .'the payment date (docs/23 §3.7 decision 15); provision the fiscal year first.',
            $date
        ));
    }

    public static function purchaseSupplierMismatch(int $purchaseId, int $supplierId): self
    {
        return new self(sprintf(
            'Supplier payment refused: purchase #%d does not belong to supplier #%d — a linked '
            .'purchase is the one being paid.',
            $purchaseId,
            $supplierId
        ));
    }

    public static function damageReportMismatch(?int $damageReportId, bool $positiveAmount): self
    {
        if ($positiveAmount) {
            return new self(sprintf(
                'Supplier payment refused: a POSITIVE payment cannot link a damage report (#%s) — '
                .'the damage-report linkage is the CREDIT NOTE\'s (a supplier return settles as a '
                .'negative amount, decision 11).',
                $damageReportId ?? 'null'
            ));
        }

        return new self(sprintf(
            'Supplier payment refused: damage report #%s does not exist — a credit note\'s linkage '
            .'must name a real supplier return.',
            $damageReportId ?? 'null'
        ));
    }

    public static function notDraft(SupplierPayment $payment): self
    {
        return new self(sprintf(
            'Supplier payment %s is already %s — only a DRAFT payment can be confirmed (the state '
            .'machine: draft → confirmed → reversed; a confirmed payment is never re-confirmed).',
            $payment->payment_number,
            $payment->status
        ));
    }

    public static function notConfirmed(SupplierPayment $payment): self
    {
        return new self(sprintf(
            'Supplier payment %s is %s — only a CONFIRMED payment can be reversed (WF-23 step 9: '
            .'corrections are reversal transactions; a reversed payment is terminal).',
            $payment->payment_number,
            $payment->status
        ));
    }

    public static function reversalReasonRequired(): self
    {
        return new self(
            'Supplier payment reversal refused: a REASON is required (WF-23 step 9 — the correction '
            .'is documented in the audit and on the original row).'
        );
    }

    public static function mainAccountMissing(): self
    {
        return new self(
            'Supplier payment confirm refused: the Main Branch has no branch cash account to debit — '
            .'branch accounts are seeded per active physical branch (the 5.4 hand-off); provision '
            .'the Main Branch account first.'
        );
    }
}
