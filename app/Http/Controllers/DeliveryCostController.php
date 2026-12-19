<?php

namespace App\Http\Controllers;

use App\Models\CustomerPortalAccount;
use App\Models\DeliveryCost;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Lieferkosten im Admin. Die Cibena-Seite dazu liegt im CibenaCustomerPortalController.
 */
class DeliveryCostController extends Controller
{
    public function index(): View
    {
        $customers = $this->customerOptions();
        $cibenaId = (int) CustomerPortalAccount::query()
            ->where('portal_scope', CustomerPortalAccount::PORTAL_SCOPE_CIBENA)
            ->value('dolibarr_thirdparty_id');

        return view('delivery-costs.index', [
            'costs' => DeliveryCost::query()
                ->with(['ticket', 'monthlyInvoice'])
                ->orderByDesc('delivered_on')
                ->orderByDesc('id')
                ->paginate(50),
            'customers' => $customers,
            'defaultCustomerId' => $cibenaId ?: 10,
            'tickets' => Ticket::query()->where('thss', false)->latest()->limit(200)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(static::rules() + [
            'dolibarr_customer_id' => ['required', 'integer', Rule::in($this->customerOptions()->keys()->all())],
            'ticket_id' => ['nullable', 'integer', Rule::exists('tickets', 'id')->where(fn ($query) => $query->where('thss', false))],
        ]);

        static::createCost($data, null);

        return back()->with('status', 'Lieferkosten erfasst. Für die Rechnung noch aktivieren.');
    }

    public function activation(Request $request, DeliveryCost $deliveryCost): RedirectResponse
    {
        return static::applyActivation($request, $deliveryCost);
    }

    public function destroy(DeliveryCost $deliveryCost): RedirectResponse
    {
        if ($deliveryCost->isBilled()) {
            return back()->with('warning', 'Der Eintrag ist bereits abgerechnet und kann nicht gelöscht werden.');
        }

        $deliveryCost->delete();

        return back()->with('status', 'Eintrag gelöscht.');
    }

    /**
     * Nur Admin: löst einen abgerechneten Eintrag wieder von seiner Rechnung, z. B. nach einem Probelauf
     * oder einer falsch erstellten Rechnung. Er ist danach deaktiviert, damit er nicht von selbst
     * auf die nächste Rechnung wandert.
     */
    public function release(DeliveryCost $deliveryCost): RedirectResponse
    {
        $deliveryCost->update(['monthly_invoice_id' => null, 'is_active' => false]);

        return back()->with('status', 'Eintrag wieder freigegeben (deaktiviert).');
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'delivered_on' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'amount_gross' => ['required', 'numeric', 'min:0.01', 'max:99999.99'],
            'billing_month' => ['nullable', 'date_format:Y-m'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function createCost(array $data, ?string $portalScope): DeliveryCost
    {
        return DeliveryCost::query()->create([
            'dolibarr_customer_id' => (int) $data['dolibarr_customer_id'],
            'ticket_id' => $data['ticket_id'] ?? null,
            'delivered_on' => $data['delivered_on'],
            'description' => $data['description'],
            'amount_gross' => round((float) $data['amount_gross'], 2),
            'billing_month' => $data['billing_month'] ?? substr((string) $data['delivered_on'], 0, 7),
            'is_active' => false,
            'created_by_portal' => $portalScope,
        ]);
    }

    public static function applyActivation(Request $request, DeliveryCost $deliveryCost): RedirectResponse
    {
        $data = $request->validate([
            'billing_month' => ['required', 'date_format:Y-m'],
            'is_active' => ['required', 'boolean'],
        ]);

        if ($deliveryCost->isBilled()) {
            return back()->with('warning', 'Der Eintrag ist bereits abgerechnet und kann nicht mehr geändert werden.');
        }

        $deliveryCost->update([
            'billing_month' => $data['billing_month'],
            'is_active' => (bool) $data['is_active'],
        ]);

        return back()->with('status', $deliveryCost->is_active ? 'Für die Monatsrechnung aktiviert.' : 'Deaktiviert.');
    }

    /**
     * Mögliche Rechnungsempfänger: Portal-Konten und alle Kunden, für die es Tickets gibt.
     *
     * @return Collection<int, string>  Dolibarr-Kunden-ID => Name
     */
    private function customerOptions(): Collection
    {
        $fromTickets = Ticket::query()
            ->select('dolibarr_customer_id', 'customer_name_snapshot')
            ->distinct()
            ->get()
            ->pluck('customer_name_snapshot', 'dolibarr_customer_id');

        $fromAccounts = CustomerPortalAccount::query()
            ->whereNotNull('dolibarr_thirdparty_id')
            ->get()
            ->pluck('company_name', 'dolibarr_thirdparty_id');

        // union() behält die IDs als Schlüssel; Portal-Konten haben Vorrang.
        return $fromAccounts->union($fromTickets)->sort();
    }
}
