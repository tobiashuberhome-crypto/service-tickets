<?php

namespace App\Http\Controllers;

use App\Models\CustomerMachineProfile;
use App\Models\CustomerPortalAccount;
use App\Models\DeliveryCost;
use App\Models\ServiceDefault;
use App\Models\SparePart;
use App\Models\Ticket;
use App\Models\TicketPart;
use App\Models\TicketServiceLine;
use App\Services\Dolibarr\DolibarrClient;
use App\Services\Tickets\GeiserInvoiceCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CibenaCustomerPortalController extends GeiserCustomerPortalController
{
    protected const CUSTOMER_ID = 10;
    protected const SESSION_KEY = 'cibena_customer_portal_account_id';
    protected const PORTAL_SCOPE = CustomerPortalAccount::PORTAL_SCOPE_CIBENA;
    protected const PORTAL_ROUTE_PREFIX = 'cibena-portal';
    protected const VIEW_PREFIX = 'customer-portal-cibena';
    protected const PORTAL_NAME = 'Cibena-Serviceportal';

    /**
     * @return array<int>
     */
    protected function customerIdsForPortal(CustomerPortalAccount $account): array
    {
        return array_values(array_unique([
            9,
            10,
            (int) $account->dolibarr_thirdparty_id,
        ]));
    }

    /**
     * Il-Coccolino-Tickets, die im Admin mit "THSS" markiert wurden, sind fuer Cibena tabu:
     * kein Dashboard/Historie/Maschinenprofil, kein Direktzugriff (canViewTicket), keine Aufnahme
     * in Cibena-Monatsrechnungen oder -Lieferscheine.
     *
     * @param Builder<Ticket> $query
     * @return Builder<Ticket>
     */
    protected function applyPortalVisibility(Builder $query): Builder
    {
        return $query->where('thss', false);
    }

    /**
     * Maschinenprofile, zu denen es ein THSS-Ticket gibt, sind fuer Cibena nicht abrufbar
     * (sonst wuerden Kontakt-/Maschinendaten solcher Maschinen ueber die Seriennummer-Suche sichtbar).
     *
     * @param Builder<CustomerMachineProfile> $query
     * @return Builder<CustomerMachineProfile>
     */
    protected function applyProfileVisibility(Builder $query): Builder
    {
        return $query->whereNotIn('id', Ticket::query()
            ->where('thss', true)
            ->whereNotNull('customer_machine_profile_id')
            ->select('customer_machine_profile_id'));
    }

    protected function supportsPriority(): bool
    {
        return false;
    }

    /**
     * Cibena sieht die Status "bei CG" / "an TH übergeben", setzt sie aber nicht.
     */
    protected function canSetCgStatus(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        return false;
    }

    public function showTicket(Request $request, Ticket $ticket): \Illuminate\View\View
    {
        $view = parent::showTicket($request, $ticket);

        return $view->with([
            'canEditPositions' => $this->canEditPositions($this->account($request), $ticket),
            'serviceDefaults' => ServiceDefault::query()->where('active', true)->orderBy('label')->get(),
            'spareParts' => SparePart::query()->active()->orderBy('part_ref')->get(['part_ref', 'label']),
        ]);
    }

    /**
     * Positionen bleiben änderbar, solange das Ticket offen ist und weder auf einer Monatsrechnung
     * steht noch eine Dolibarr-Rechnung hat - sonst würde sich ein fertiger Beleg nachträglich ändern.
     */
    protected function canEditPositions(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        return $this->canViewTicket($account, $ticket)
            && ! $ticket->isDone()
            && ! $ticket->dolibarr_invoice_id
            && ! $ticket->monthlyInvoices()->exists();
    }

    public function storeTicketPart(Request $request, Ticket $ticket): RedirectResponse
    {
        return $this->guardPositions($request, $ticket)
            ?? app(TicketPartController::class)->scanStore($request, $ticket);
    }

    public function storeTicketManualLines(Request $request, Ticket $ticket): RedirectResponse
    {
        return $this->guardPositions($request, $ticket)
            ?? app(TicketPartController::class)->storeManualLines($request, $ticket);
    }

    public function destroyTicketPart(Request $request, Ticket $ticket, TicketPart $ticketPart): RedirectResponse
    {
        return $this->guardPositions($request, $ticket)
            ?? app(TicketPartController::class)->destroy($ticket, $ticketPart);
    }

    public function storeTicketServiceLine(Request $request, Ticket $ticket, DolibarrClient $dolibarr): RedirectResponse
    {
        if ($blocked = $this->guardPositions($request, $ticket)) {
            return $blocked;
        }

        $data = $request->validate([
            'service_default_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:100', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);
        $default = ServiceDefault::query()->where('active', true)->findOrFail($data['service_default_id']);

        if ($ticket->serviceLines()->where('product_ref', $default->product_ref)->exists()) {
            return back()->with('warning', 'Diese Leistung steht schon auf dem Ticket. Bitte dort die Menge ändern.');
        }

        try {
            $product = $dolibarr->findProductByRef($default->product_ref);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Cibena-Portal: Preis der Leistung konnte nicht geladen werden.', [
                'product_ref' => $default->product_ref,
                'error' => $exception->getMessage(),
            ]);
            $product = null;
        }

        // Ohne Preis stünde die Leistung mit 0 € auf der Rechnung.
        if (! isset($product['price'])) {
            return back()->with('warning', 'Der Preis dieser Leistung konnte nicht geladen werden. Bitte später erneut versuchen.');
        }

        $ticket->serviceLines()->create([
            'service_default_id' => $default->id,
            'product_ref' => $default->product_ref,
            'label_snapshot' => $product['label'] ?? $default->label ?? $default->product_ref,
            'quantity' => $data['quantity'],
            'sales_price_snapshot' => $product['price'],
            'vat_rate_snapshot' => $product['vat_rate'] ?? 19,
            'added_via_portal' => true,
        ]);
        $ticket->forceFill(['sync_status' => Ticket::SYNC_PENDING])->save();

        return back()->with('status', 'Leistung hinzugefügt.');
    }

    public function updateTicketServiceLine(Request $request, Ticket $ticket, TicketServiceLine $ticketServiceLine): RedirectResponse
    {
        return $this->guardPositions($request, $ticket)
            ?? app(TicketServiceLineController::class)->update($request, $ticket, $ticketServiceLine);
    }

    public function destroyTicketServiceLine(Request $request, Ticket $ticket, TicketServiceLine $ticketServiceLine): RedirectResponse
    {
        if ($blocked = $this->guardPositions($request, $ticket)) {
            return $blocked;
        }

        abort_unless((int) $ticketServiceLine->ticket_id === (int) $ticket->id, 404);

        if ($ticketServiceLine->dolibarr_order_line_id) {
            return back()->with('warning', 'Diese Leistung wurde bereits übertragen und kann nicht entfernt werden.');
        }

        $ticketServiceLine->delete();
        $ticket->forceFill(['sync_status' => Ticket::SYNC_PENDING])->save();

        return back()->with('status', 'Leistung entfernt.');
    }

    /** Fremde Tickets: 403. Gesperrte Positionen: Hinweis. Sonst null. */
    private function guardPositions(Request $request, Ticket $ticket): ?RedirectResponse
    {
        $account = $this->account($request);
        abort_unless($this->canViewTicket($account, $ticket), 403);

        return $this->canEditPositions($account, $ticket)
            ? null
            : back()->with('warning', 'Die Positionen dieses Tickets können nicht mehr geändert werden.');
    }

    protected function supportsDeliveryCosts(): bool
    {
        return true;
    }

    public function deliveryCosts(Request $request): \Illuminate\View\View
    {
        $account = $this->account($request);
        $visibleTickets = fn () => $this->applyPortalVisibility(
            Ticket::query()->whereIn('dolibarr_customer_id', $this->customerIdsForPortal($account))
        );

        return view('customer-portal-cibena.delivery-costs', [
            'account' => $account,
            'costs' => DeliveryCost::query()
                ->withoutThss()
                ->where('dolibarr_customer_id', $account->dolibarr_thirdparty_id)
                ->with([
                    // Ticketnummern fremder Kunden bleiben im Portal unsichtbar.
                    'ticket' => fn ($relation) => $relation->whereIn('dolibarr_customer_id', $this->customerIdsForPortal($account)),
                    'monthlyInvoice',
                ])
                ->orderByDesc('delivered_on')
                ->orderByDesc('id')
                ->paginate(50),
            'tickets' => $visibleTickets()->latest()->limit(200)->get(),
        ]);
    }

    public function storeDeliveryCost(Request $request): RedirectResponse
    {
        $account = $this->account($request);
        $data = $request->validate(DeliveryCostController::rules() + ['ticket_id' => ['nullable', 'integer']]);

        if (! empty($data['ticket_id'])) {
            abort_unless($this->canViewTicket($account, Ticket::query()->findOrFail($data['ticket_id'])), 403);
        }

        DeliveryCostController::createCost(
            ['dolibarr_customer_id' => $account->dolibarr_thirdparty_id] + $data,
            static::PORTAL_SCOPE
        );

        return back()->with('status', 'Lieferkosten erfasst. Für die Rechnung noch aktivieren.');
    }

    public function updateDeliveryCostActivation(Request $request, DeliveryCost $deliveryCost): RedirectResponse
    {
        $this->authorizeDeliveryCost($request, $deliveryCost);

        return DeliveryCostController::applyActivation($request, $deliveryCost);
    }

    public function destroyDeliveryCost(Request $request, DeliveryCost $deliveryCost): RedirectResponse
    {
        $this->authorizeDeliveryCost($request, $deliveryCost);

        // Vom Admin erfasste Einträge darf Cibena (de)aktivieren, aber nicht löschen.
        abort_if($deliveryCost->created_by_portal !== static::PORTAL_SCOPE, 403);

        if ($deliveryCost->isBilled()) {
            return back()->with('warning', 'Der Eintrag ist bereits abgerechnet und kann nicht gelöscht werden.');
        }

        $deliveryCost->delete();

        return back()->with('status', 'Eintrag gelöscht.');
    }

    private function authorizeDeliveryCost(Request $request, DeliveryCost $deliveryCost): void
    {
        $account = $this->account($request);

        abort_unless(
            $deliveryCost->dolibarr_customer_id === (int) $account->dolibarr_thirdparty_id
            && DeliveryCost::query()->withoutThss()->whereKey($deliveryCost->getKey())->exists(),
            403
        );
    }

    public function monthlyInvoices(Request $request): \Illuminate\View\View
    {
        $account = $this->account($request);

        $invoices = \App\Models\MonthlyInvoice::query()
            ->where('portal_scope', static::PORTAL_SCOPE)
            ->where('dolibarr_customer_id', $account->dolibarr_thirdparty_id)
            ->whereHas('tickets', fn ($ticketQuery) => $this->applyPortalVisibility($ticketQuery))
            ->with(['tickets' => fn ($ticketRelation) => $this->applyPortalVisibility($ticketRelation->getQuery())])
            ->orderByDesc('invoice_year')
            ->orderByDesc('invoice_month')
            ->orderByDesc('sequence_number')
            ->paginate(20);

        return view('customer-portal-cibena.monthly-invoices', [
            'account' => $account,
            'invoices' => $invoices,
        ]);
    }
	public function downloadMonthlyInvoice(Request $request, \App\Models\MonthlyInvoice $monthlyInvoice, \App\Services\Dolibarr\DolibarrClient $dolibarr, GeiserInvoiceCalculator $invoiceCalculator)
{
    $account = $this->account($request);

    abort_unless(
        $monthlyInvoice->portal_scope === static::PORTAL_SCOPE
        && (int) $monthlyInvoice->dolibarr_customer_id === (int) $account->dolibarr_thirdparty_id,
        403
    );

    // THSS-Tickets duerfen niemals in einer Cibena-Rechnung auftauchen, auch nicht, wenn sie
    // erst nach Erstellung der Rechnung so gekennzeichnet wurden.
    $tickets = $this->applyPortalVisibility($monthlyInvoice->tickets()->getQuery())
        ->with(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines'])
        ->orderBy('acceptance_date')
        ->orderBy('ticket_number')
        ->get();

    abort_if($tickets->isEmpty(), 404);

    try {
        $invoiceRecipient = $dolibarr->getCustomer((int) $monthlyInvoice->dolibarr_customer_id);
    } catch (\Throwable $exception) {
        \Illuminate\Support\Facades\Log::warning('Monatsrechnung-Download: Dolibarr-Kunde konnte nicht geladen werden, verwende Ticket-Snapshot.', [
            'dolibarr_customer_id' => $monthlyInvoice->dolibarr_customer_id,
            'error' => $exception->getMessage(),
        ]);
        $invoiceRecipient = ['name' => $tickets->first()?->customer_name_snapshot];
    }

    $invoiceSummary = $invoiceCalculator->withDeliveryCosts(
        $invoiceCalculator->summarizeMany($tickets),
        $monthlyInvoice->deliveryCosts()->withoutThss()->with('ticket')->get()
    );

    $payload = array_merge($invoiceSummary, [
        'tickets' => $tickets,
        'createdAt' => $monthlyInvoice->generated_at ?? now(),
        'monthLabel' => $monthlyInvoice->invoice_label,
        'sender' => config('geiser_invoice.sender', []),
        'bank' => config('geiser_invoice.bank', []),
        'footerNote' => (string) config('geiser_invoice.footer_note', ''),
        'invoiceRecipient' => $invoiceRecipient,
        'monthlyInvoice' => $monthlyInvoice,
    ]);

    if (! class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
        return response()->view($this->portalView('monthly-invoice'), $payload);
    }

    $fileName = 'monatsrechnung-'.$monthlyInvoice->month_key.'-'.$monthlyInvoice->sequence_number.'.pdf';

    $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView($this->portalView('monthly-invoice'), $payload)
        ->setPaper('a4', 'portrait');

    return $pdf->download($fileName);
	}
}