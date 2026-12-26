<?php

namespace App\Modules\Cash\Exceptions;

use App\Modules\Cash\Models\CashAccount;
use RuntimeException;

/**
 * Thrown by CashLedgerService when a posting violates the ledger's
 * rules. TYPED (the OriginalSaleNotFoundException convention): the flow
 * sessions (6.2+) and the UI (6.7/6.8) render failures from the type,
 * not from string matching.
 *
 * Error shapes (the GarmentNotAvailableException convention):
 *   - unknown_type      — the type is not in the service's DECLARED set
 *                         (the R2-guard philosophy applied to money: the
 *                         exception MESSAGE names the offending type).
 *   - zero_amount       — the ledger records money that MOVED (the
 *                         amount <> 0 CHECK's mirror — refused app-side
 *                         with a named message before the CHECK ever
 *                         fires).
 *   - inactive_account  — the account row is deactivated (the admin
 *                         off-switch refuses NEW postings; existing rows
 *                         are never mutated).
 *   - distinct_accounts — postPair() received the SAME account twice
 *                         (a two-account move needs two distinct rows —
 *                         the ascending-id lock discipline is undefined
 *                         otherwise).
 */
class CashLedgerException extends RuntimeException
{
    public static function unknownType(string $type, array $declared): self
    {
        return new self(sprintf(
            'Unknown cash ledger type "%s" — refused by CashLedgerService (the R2-guard rule). '
            .'Declared types: %s. No ledger row was written.',
            $type,
            implode(', ', $declared)
        ));
    }

    public static function zeroAmount(string $type): self
    {
        return new self(sprintf(
            'Cash ledger posting refused: amount must be non-zero (type "%s", the amount <> 0 CHECK mirror). '
            .'The ledger records money that MOVED — a zero row would be a fiction.',
            $type
        ));
    }

    public static function inactiveAccount(CashAccount $account): self
    {
        return new self(sprintf(
            'Cash account #%d (%s) is INACTIVE — new postings are refused. '
            .'Reactivate it through the admin surface before posting.',
            $account->id,
            $account->account_type
        ));
    }

    public static function distinctAccountsRequired(): self
    {
        return new self(
            'postPair() refused: both legs resolved to the SAME cash account — '
            .'a two-account move requires two distinct accounts (the ascending-id '
            .'lock discipline is undefined for a degenerate pair).'
        );
    }
}
