<?php

namespace App\Modules\Courier\Http\Livewire\Settlements;

use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Services\CourierSettlementService;
use App\Modules\Online\Models\OnlineOrder;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * CourierSettlementCreate — WF-16 steps 1-4: the statement entry form
 * (header + paste/enter lines), the live match-status preview and the
 * confirm (Session 4.8).
 *
 * THIN OVER THE SERVICES: every money rule lives in
 * CourierSettlementService. The component owns ONLY the presentation —
 * the line-row editor, the bulk paste parser (comma/tab separated:
 * reference, collected, charge, fee, net — charge/fee optional, net
 * defaults to the collected), the preview that calls createSettlement
 * (PURE READ — the service writes nothing) and the confirm that rebuilds
 * the classification from the CURRENT form input and hands it to
 * confirmSettlement. Nothing is cached between preview and confirm: the
 * form fields are the single source of truth, so what the supervisor
 * confirms is exactly what is on screen (and the service re-validates +
 * re-verifies every state rule under the row locks — a stale preview can
 * never confirm).
 *
 * The preview is carried as a PLAIN ARRAY payload (built from the
 * service's classified lines) — never a serialized Eloquent graph.
 *
 * Authorization: the courier.settlement.reconcile token (policy
 * reconcile) — online_supervisor + admin only; service validation
 * failures render verbatim (the 4.7 modal pattern). On success the
 * component redirects to the settlement's view page.
 */
class CourierSettlementCreate extends Component
{
    public string $settlementDate = '';

    public string $netAmountReceived = '';

    public string $notes = '';

    /** @var array<int, array{ref: string, collected: string, charge: string, fee: string, net: string}> */
    public array $lines = [];

    public string $pasteBox = '';

    /**
     * The live match-status preview payload:
     *   lines   — per-line display rows (ref, collected, net, status,
     *             resolved order number, shortfall/excess amount)
     *   totals  — the RECOMPUTED header figures (the client's were never read)
     *   disputed — whether any line needs investigation
     *   settlement_number_preview — null until confirm assigns the real one
     */
    public array $preview = [];

    public ?string $previewError = null;

    public function mount(): void
    {
        $this->settlementDate = now()->toDateString();
        $this->addLine();
    }

    public function addLine(): void
    {
        $this->lines[] = ['ref' => '', 'collected' => '', 'charge' => '0', 'fee' => '0', 'net' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    /**
     * Parse the bulk paste box into the line rows — one statement line
     * per input row, comma or tab separated:
     *   reference, collected, charge, fee, net
     * (charge and fee may be omitted — they default to 0; net defaults
     * to the collected). Existing rows are REPLACED: the paste box is
     * the statement, not an append.
     */
    public function parsePaste(): void
    {
        $this->preview = [];
        $this->previewError = null;

        $rows = preg_split('/\r\n|\r|\n/', trim($this->pasteBox)) ?: [];
        $parsed = [];

        foreach ($rows as $row) {
            $row = trim($row);

            if ($row === '') {
                continue;
            }

            $cells = array_map(
                fn (string $cell) => trim($cell),
                preg_split('/\t|,/', $row) ?: []
            );

            if (count($cells) < 2) {
                $this->addError('pasteBox', __('Each pasted row needs at least: reference, collected. Tab or comma separated.'));

                return;
            }

            $parsed[] = [
                'ref' => $cells[0],
                'collected' => $cells[1],
                'charge' => $cells[2] ?? '0',
                'fee' => $cells[3] ?? '0',
                'net' => $cells[4] ?? $cells[1],
            ];
        }

        if ($parsed === []) {
            $this->addError('pasteBox', __('Nothing to parse — paste one statement line per row.'));

            return;
        }

        $this->lines = $parsed;
        $this->pasteBox = '';

        // Straight into the preview — the paste IS the statement.
        $this->previewMatch();
    }

    /**
     * The LIVE match-status preview — the service classifies every line
     * (pure read, zero writes) and the component shows the per-line
     * statuses, the recomputed totals and the discrepancy summary.
     */
    public function previewMatch(): void
    {
        $this->preview = [];
        $this->previewError = null;

        try {
            $classified = app(CourierSettlementService::class)
                ->createSettlement($this->headerInput(), $this->lineInput(), auth()->user());
        } catch (ValidationException $e) {
            $this->previewError = implode(' ', collect($e->errors())->flatten()->all());

            return;
        }

        $this->preview = [
            'lines' => $classified->lines->map(fn ($line) => [
                'ref' => (string) $line->courier_tracking_ref,
                'collected' => number_format((float) $line->cod_collected, 2),
                'net' => number_format((float) $line->net_amount, 2),
                'status' => $line->match_status,
                'status_label' => CourierSettlement::matchStatusLabels()[$line->match_status],
                'order_number' => $line->online_order_id
                    ? OnlineOrder::find($line->online_order_id)?->order_number
                    : null,
                'discrepancy' => in_array($line->match_status, [CourierSettlement::MATCH_SHORT, CourierSettlement::MATCH_EXCESS], true)
                    ? number_format((float) $line->cod_collected - (float) $line->order?->total_amount, 2)
                    : null,
            ])->all(),
            'totals' => [
                'collected' => number_format((float) $classified->total_cod_collected, 2),
                'charges' => number_format((float) $classified->total_courier_charges, 2),
                'fees' => number_format((float) $classified->total_cod_fees, 2),
                'deductions' => number_format((float) $classified->total_deductions, 2),
                'net' => number_format((float) $classified->net_amount_received, 2),
            ],
            'disputed' => $classified->lines->contains(
                fn ($line) => in_array($line->match_status, [
                    CourierSettlement::MATCH_UNMATCHED,
                    CourierSettlement::MATCH_SHORT,
                    CourierSettlement::MATCH_EXCESS,
                    CourierSettlement::MATCH_DUPLICATE,
                ], true)
            ),
        ];
    }

    /**
     * WF-16 step 4 — confirm. The classification is rebuilt from the
     * CURRENT form input (never a cached preview) and handed to the
     * service's ONE write transaction.
     */
    public function confirmSettlement()
    {
        $this->previewError = null;

        try {
            $settlement = app(CourierSettlementService::class)
                ->createSettlement($this->headerInput(), $this->lineInput(), auth()->user());

            $confirmed = app(CourierSettlementService::class)->confirmSettlement($settlement, auth()->user());
        } catch (ValidationException $e) {
            $this->previewError = implode(' ', collect($e->errors())->flatten()->all());

            return;
        }

        session()->flash('success', __('Courier settlement :number confirmed — the online channel account was credited :amount.', [
            'number' => $confirmed->settlement_number,
            'amount' => number_format((float) $confirmed->net_amount_received, 2),
        ]));

        return redirect()->route('courier.settlements.show', $confirmed);
    }

    protected function headerInput(): array
    {
        return [
            'settlement_date' => $this->settlementDate,
            'net_amount_received' => $this->netAmountReceived,
            'notes' => $this->notes,
        ];
    }

    protected function lineInput(): array
    {
        return array_map(fn (array $line) => [
            'courier_tracking_ref' => $line['ref'],
            'cod_collected' => $line['collected'],
            'courier_charge' => $line['charge'],
            'cod_fee' => $line['fee'],
            'net_amount' => $line['net'],
        ], $this->lines);
    }

    public function render()
    {
        $this->authorize('reconcile', CourierSettlement::class);

        // The status-badge vocabulary for the preview table.
        return view('livewire.courier.settlements.create', [
            'matchLabels' => CourierSettlement::matchStatusLabels(),
        ])->layout('layouts.app');
    }
}
