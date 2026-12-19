<?php

namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\CustomerMachine;
use App\Models\CustomerMachineProfile;
use App\Models\CustomerPortalAccount;
use App\Models\CustomerPortalMagicLink;
use App\Models\DeliveryCost;
use App\Models\MonthlyInvoice;
use App\Models\Ticket;
use App\Services\Dolibarr\DolibarrClient;
use App\Services\Ocr\OcrService;
use App\Services\Ocr\OcrDataParser;
use App\Services\Tickets\DolibarrOrderSyncService;
use App\Services\Tickets\GeiserInvoiceCalculator;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class GeiserCustomerPortalController extends Controller
{
    protected const CUSTOMER_ID = 9;
    protected const SESSION_KEY = 'geiser_customer_portal_account_id';
    protected const PORTAL_SCOPE = CustomerPortalAccount::PORTAL_SCOPE_GEISER;
    protected const PORTAL_ROUTE_PREFIX = 'geiser-portal';
    protected const VIEW_PREFIX = 'customer-portal-geiser';
    protected const PORTAL_NAME = 'Il Coccolino-Serviceportal';
    private const ESTIMATE_DEFINITIONS = [
        'estimate_qty_tech' => ['label' => 'Arbeitseinheit Technik', 'hint' => '10 Minuten pro Einheit', 'unit_price' => 16.90],
        'estimate_qty_service_fee' => ['label' => 'Servicegebuehr', 'hint' => 'Abwicklung Auftrag sowie Transport in die Werkstatt und zurueck', 'unit_price' => 29.00],
        'estimate_qty_vde' => ['label' => 'VDE-Pruefung', 'hint' => 'Schutzleiter- und Isolationspruefung', 'unit_price' => 6.50],
        'estimate_qty_consumables' => ['label' => 'Verbrauchsmaterialien', 'hint' => 'Nadel, Faden sowie Fette und Oele', 'unit_price' => 4.50],
    ];
    private const ESTIMATE_DEFAULT_QUANTITIES = [
        'estimate_qty_tech' => 9.0,
        'estimate_qty_service_fee' => 1.0,
        'estimate_qty_vde' => 1.0,
        'estimate_qty_consumables' => 1.0,
        'repair_approval_limit' => 200.00,
    ];

    protected function portalRouteName(string $name): string
    {
        return static::PORTAL_ROUTE_PREFIX.'.'.$name;
    }

    protected function portalRoute(string $name, mixed $parameters = [], bool $absolute = true): string
    {
        return route($this->portalRouteName($name), $parameters, $absolute);
    }

    protected function portalView(string $view): string
    {
        return static::VIEW_PREFIX.'.'.$view;
    }

    public function home(Request $request): View
    {
        return view($this->portalView('home'), [
            'account' => $this->optionalAccount($request),
        ]);
    }

    public function login(): View
    {
        return view($this->portalView('login'));
    }

    public function sendMagicLink(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $account = $this->findPortalAccountByEmail($data['email']);

        if ($account) {
            $plainToken = Str::random(64);
            $magicLink = CustomerPortalMagicLink::query()->create([
                'customer_portal_account_id' => $account->id,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now()->addMinutes(30),
            ]);

            $url = $this->portalRoute('magic', ['token' => $plainToken]);

            try {
                Mail::raw("Guten Tag,\n\nueber den folgenden Link koennen Sie sich im Il Coccolino-Serviceportal anmelden. Der Link ist 30 Minuten gueltig und kann nur einmal verwendet werden:\n\n{$url}\n\nFalls Sie diesen Link nicht angefordert haben, koennen Sie diese E-Mail ignorieren.\n", function ($message) use ($account): void {
                    $message->to($account->email)->subject('Ihr Zugang zum Il Coccolino-Serviceportal');
                });
            } catch (Throwable $exception) {
                Log::warning('Magic-Link-Mail fuer Geiser-Portal konnte nicht gesendet werden.', [
                    'account_id' => $account->id,
                    'magic_link_id' => $magicLink->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return back()->with('status', 'Falls fuer diese E-Mail ein '.static::PORTAL_NAME.' existiert, wurde ein Magic Link versendet.');
    }

    public function loginWithPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $account = $this->findPortalAccountByEmail($data['email']);

        $password = (string) ($account?->password ?? '');
        $passwordMatches = $account
            && $password !== ''
            && (
                Hash::check($data['password'], $password)
                || hash_equals($password, $data['password'])
            );

        if (! $passwordMatches) {
            throw ValidationException::withMessages([
                'email' => 'E-Mail oder Passwort ist ungueltig.',
            ]);
        }

        $account->forceFill(['last_login_at' => now()])->save();

        $request->session()->regenerate();
        $request->session()->put(static::SESSION_KEY, $account->id);

        return redirect()->route($this->portalRouteName('dashboard'))->with('status', 'Sie sind im '.static::PORTAL_NAME.' angemeldet.');
    }

    public function sendPasswordResetLink(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $account = $this->findPortalAccountByEmail($data['email']);

        if ($account) {
            try {
                $plainToken = Str::random(64);
                $magicLink = CustomerPortalMagicLink::query()->create([
                    'customer_portal_account_id' => $account->id,
                    'token_hash' => hash('sha256', $plainToken),
                    'expires_at' => now()->addHours(12),
                ]);

                $url = $this->portalRoute('password.reset.form', ['token' => $plainToken]);

                Mail::raw("Guten Tag,\n\nueber den folgenden Link koennen Sie ein neues Passwort fuer das Il Coccolino-Serviceportal vergeben. Der Link ist 12 Stunden gueltig und kann nur einmal verwendet werden:\n\n{$url}\n\nFalls Sie diese Anfrage nicht gestellt haben, koennen Sie diese E-Mail ignorieren.\n", function ($message) use ($account): void {
                    $message->to($account->email)->subject('Neues Passwort fuer Il Coccolino-Serviceportal');
                });
            } catch (Throwable $exception) {
                Log::warning('Passwort-Reset-Mail fuer Geiser-Portal konnte nicht gesendet werden.', [
                    'account_id' => $account->id,
                    'magic_link_id' => $magicLink->id ?? null,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return back()->with('status', 'Falls fuer diese E-Mail ein '.static::PORTAL_NAME.' existiert, wurde ein Link zur Passwortvergabe versendet.');
    }

    public function showPasswordResetForm(string $token): View|RedirectResponse
    {
        $magicLink = $this->usablePortalMagicLink($token);
        if (! $magicLink) {
            return redirect()->route($this->portalRouteName('login'))->with('warning', 'Der Link zur Passwortvergabe ist ungueltig oder abgelaufen. Bitte fordern Sie einen neuen Link an.');
        }

        return view($this->portalView('password-reset'), [
            'token' => $token,
            'email' => $magicLink->account?->email,
        ]);
    }

    public function resetPassword(Request $request, string $token): RedirectResponse
    {
        $magicLink = $this->usablePortalMagicLink($token);
        if (! $magicLink || ! $magicLink->account) {
            return redirect()->route($this->portalRouteName('login'))->with('warning', 'Der Link zur Passwortvergabe ist ungueltig oder abgelaufen. Bitte fordern Sie einen neuen Link an.');
        }

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);

        $magicLink->account->forceFill([
            'password' => Hash::make($data['password']),
            'last_login_at' => now(),
        ])->save();
        $magicLink->forceFill(['used_at' => now()])->save();

        $request->session()->regenerate();
        $request->session()->put(static::SESSION_KEY, $magicLink->account->id);

        return redirect()->route($this->portalRouteName('dashboard'))->with('status', 'Ihr Passwort wurde erfolgreich gesetzt und Sie sind nun angemeldet.');
    }

    public function consumeMagicLink(Request $request, string $token): RedirectResponse
    {
        $magicLink = $this->usablePortalMagicLink($token);
        if (! $magicLink || ! $magicLink->account) {
            return redirect()->route($this->portalRouteName('login'))->with('warning', 'Der Magic Link ist ungueltig oder abgelaufen. Bitte fordern Sie einen neuen Link an.');
        }

        $magicLink->forceFill(['used_at' => now()])->save();
        $magicLink->account->forceFill(['last_login_at' => now()])->save();

        $request->session()->regenerate();
        $request->session()->put(static::SESSION_KEY, $magicLink->account->id);

        return redirect()->route($this->portalRouteName('dashboard'))->with('status', 'Sie sind im '.static::PORTAL_NAME.' angemeldet.');
    }

    public function dashboard(Request $request): View
    {
        $account = $this->account($request);
        $hideReturned = $request->boolean('hide_returned');
        $customerIds = $this->customerIdsForPortal($account);
        $tickets = $this->applyPortalVisibility(Ticket::query()->whereIn('dolibarr_customer_id', $customerIds))
            ->when($hideReturned, fn ($query) => $query->where('machine_returned', false))
            ->with(['customerMachine', 'customerMachineProfile'])
            ->latest()
            ->get();

        $monthGroups = $tickets
            ->groupBy(function (Ticket $ticket): string {
                $date = $ticket->acceptance_date ?? $ticket->created_at;

                return $date ? $date->copy()->startOfMonth()->toDateString() : now()->startOfMonth()->toDateString();
            })
            ->map(function ($monthTickets, string $monthKey): array {
                $monthStart = now()->parse($monthKey)->startOfMonth();

                return [
                    'key' => $monthKey,
                    'label' => $monthStart->locale('de')->translatedFormat('F Y'),
                    'tickets' => $monthTickets->sortBy(fn (Ticket $ticket) => $ticket->acceptance_date ?? $ticket->created_at),
                ];
            })
            ->sortKeysDesc();

        return view($this->portalView('dashboard'), [
            'account' => $account,
            'tickets' => $tickets,
            'hideReturned' => $hideReturned,
            'monthGroups' => $monthGroups,
            'customerStatusLabels' => $tickets->mapWithKeys(fn (Ticket $t) => [$t->id => $this->customerVisibleStatus($t)]),
        ]);
    }

    public function generateMonthlyInvoice(Request $request, DolibarrClient $dolibarr, GeiserInvoiceCalculator $invoiceCalculator)
    {
        $account = $this->account($request);
        $data = $request->validate([
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'exists:tickets,id'],
        ]);

        $customerIds = $this->customerIdsForPortal($account);
        $tickets = $this->applyPortalVisibility(Ticket::query()->whereIn('dolibarr_customer_id', $customerIds))
            ->with(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines'])
            ->whereIn('id', $data['ticket_ids'])
            ->orderBy('acceptance_date')
            ->orderBy('ticket_number')
            ->get();

        if ($tickets->isEmpty()) {
            return redirect()->route($this->portalRouteName('dashboard'))
                ->with('warning', 'Es wurden keine Tickets fÃ¼r die Monatsrechnung ausgewÃ¤hlt.');
        }

        try {
            $invoiceRecipient = $dolibarr->getCustomer((int) $account->dolibarr_thirdparty_id);
        } catch (Throwable $exception) {
            Log::warning('Monatsrechnung (Portal): Dolibarr-Kunde konnte nicht geladen werden, verwende Konto-Snapshot.', [
                'dolibarr_thirdparty_id' => $account->dolibarr_thirdparty_id,
                'error' => $exception->getMessage(),
            ]);
            $invoiceRecipient = ['name' => $account->company_name];
        }

        $invoiceSummary = $invoiceCalculator->summarizeMany($tickets);

        $hoursLines = collect($invoiceSummary['invoiceLines'])->where('is_nm_service', true)->values();
        $monthlyTotalHours = round((float) $hoursLines->sum('quantity'), 2);

        // Ohne Auswahl gilt wie bisher das Abnahmedatum des ersten Tickets.
        $selectedMonth = $request->validate(['invoice_month' => ['nullable', 'date_format:Y-m']])['invoice_month'] ?? null;
        $monthDate = $selectedMonth
            ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $selectedMonth)
            : ($tickets->first()->acceptance_date ?? $tickets->first()->created_at ?? now());
        $monthLabel = $monthDate->copy()->locale('de')->translatedFormat('F Y');

        // Calculate sequence number for multiple invoices in the same month
        $existingInvoices = MonthlyInvoice::query()
            ->where('portal_scope', static::PORTAL_SCOPE)
            ->where('dolibarr_customer_id', $account->dolibarr_thirdparty_id)
            ->where('invoice_year', (int) $monthDate->format('Y'))
            ->where('invoice_month', (int) $monthDate->format('m'))
            ->max('sequence_number') ?? 0;

        $sequenceNumber = $existingInvoices + 1;
        $fileName = 'monatsrechnung-'.$monthDate->copy()->format('Y-m').'-'.$sequenceNumber.'.pdf';
        $hoursFileName = 'stundennachweis-'.$monthDate->copy()->format('Y-m').'-'.$sequenceNumber.'.pdf';

        // Create MonthlyInvoice record and associate tickets
        $monthlyInvoice = MonthlyInvoice::query()->create([
            'portal_scope' => static::PORTAL_SCOPE,
            'dolibarr_customer_id' => $account->dolibarr_thirdparty_id,
            'invoice_year' => (int) $monthDate->format('Y'),
            'invoice_month' => (int) $monthDate->format('m'),
            'sequence_number' => $sequenceNumber,
            'generated_at' => now(),
        ]);

        // Associate tickets with the invoice
        $monthlyInvoice->tickets()->attach($tickets->pluck('id')->toArray());

        if ($this->supportsDeliveryCosts()) {
            DeliveryCost::claimFor($monthlyInvoice);
            $invoiceSummary = $invoiceCalculator->withDeliveryCosts(
                $invoiceSummary,
                $monthlyInvoice->deliveryCosts()->with('ticket')->get()
            );
        }

        $letterhead = [
            'sender' => config('geiser_invoice.sender', []),
            'bank' => config('geiser_invoice.bank', []),
            'footerNote' => (string) config('geiser_invoice.footer_note', ''),
            'invoiceRecipient' => $invoiceRecipient,
        ];

        $payload = array_merge($letterhead, $invoiceSummary, [
            'tickets' => $tickets,
            'createdAt' => now(),
            'monthLabel' => $monthLabel,
            'monthlyInvoice' => $monthlyInvoice,
        ]);

        if (! class_exists(Pdf::class)) {
            return response()->view($this->portalView('monthly-invoice'), $payload);
        }

        $invoicePdfBinary = Pdf::loadView($this->portalView('monthly-invoice'), $payload)->setPaper('a4', 'portrait')->output();

        if (! class_exists(\ZipArchive::class)) {
            return response($invoicePdfBinary, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
            ]);
        }

        $hoursPayload = array_merge($letterhead, [
            'tickets' => $tickets,
            'createdAt' => now(),
            'hoursLines' => $hoursLines,
            'monthLabel' => $monthLabel,
            'monthlyTotalHours' => $monthlyTotalHours,
            'monthlyInvoice' => $monthlyInvoice,
        ]);
        $hoursPdfBinary = Pdf::loadView($this->portalView('monthly-invoice-hours'), $hoursPayload)->setPaper('a4', 'portrait')->output();

        $zipPath = tempnam(sys_get_temp_dir(), 'monatsrechnung_').'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString($fileName, $invoicePdfBinary);
        $zip->addFromString($hoursFileName, $hoursPdfBinary);
        $zip->close();

        $zipFileName = 'monatsrechnung-'.$monthDate->copy()->format('Y-m').'-'.$sequenceNumber.'.zip';

        return response()->download($zipPath, $zipFileName)->deleteFileAfterSend(true);
    }

    /**
     * Portal-Lieferschein fuer selbst gewaehlte Tickets. Noch nicht per Route freigeschaltet
     * (kein Button/Route im Kundenportal) - bereits jetzt ueber applyPortalVisibility() geschuetzt,
     * damit THSS-Tickets bei einer spaeteren Aktivierung fuer Cibena automatisch ausgeschlossen bleiben.
     */
    public function generateDeliveryNote(Request $request)
    {
        $account = $this->account($request);
        $data = $request->validate([
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer', 'exists:tickets,id'],
        ]);

        $customerIds = $this->customerIdsForPortal($account);
        $tickets = $this->applyPortalVisibility(Ticket::query()->whereIn('dolibarr_customer_id', $customerIds))
            ->whereIn('id', $data['ticket_ids'])
            ->with(['customerMachine'])
            ->orderBy('ticket_number')
            ->get();

        if ($tickets->isEmpty()) {
            return redirect()->route($this->portalRouteName('dashboard'))
                ->with('warning', 'Es wurden keine Tickets fuer den Lieferschein ausgewaehlt.');
        }

        $payload = [
            'tickets' => $tickets,
            'generated_at' => now(),
        ];

        if (! class_exists(Pdf::class)) {
            return response()->view($this->portalView('delivery-note'), $payload);
        }

        $pdf = Pdf::loadView($this->portalView('delivery-note'), $payload)->setPaper('a4', 'portrait');

        return $pdf->download('lieferschein-'.now()->format('Ymd-His').'.pdf');
    }

    public function createTicket(Request $request): View
    {
        return view($this->portalView('tickets.create'), [
            'account' => $this->account($request),
        ]);
    }

    public function history(Request $request): View
    {
        return view($this->portalView('history'), [
            'account' => $this->account($request),
            'initialSerialNumber' => trim((string) $request->query('serial_number')),
        ]);
    }

    public function findMachineProfile(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $data = $request->validate([
            'serial_number' => ['required', 'string', 'max:255'],
        ]);
        $serialNumber = trim($data['serial_number']);
        $history = $this->ticketHistoryData($account, $serialNumber);

        $customerIds = $this->customerIdsForPortal($account);
        $profile = $this->applyProfileVisibility(CustomerMachineProfile::query()
            ->whereIn('dolibarr_customer_id', $customerIds))
            ->where('serial_number', $serialNumber)
            ->first();

        if (! $profile) {
            return response()->json(array_merge(['found' => false], $history));
        }

        return response()->json(array_merge([
            'found' => true,
            'profile' => [
                'serial_number' => $profile->serial_number,
                'contact_name' => $profile->contact_name,
                'email' => $profile->email,
                'phone' => $profile->phone,
                'street' => $profile->street,
                'zip' => $profile->zip,
                'city' => $profile->city,
                'manufacturer_snapshot' => $profile->manufacturer_snapshot,
                'machine_ref_snapshot' => $profile->machine_ref_snapshot,
                'warranty_claimed' => $profile->warranty_claimed,
                'accessory_presser_foot' => $profile->accessory_presser_foot,
                'accessory_bobbin_case' => $profile->accessory_bobbin_case,
                'accessory_bobbin' => $profile->accessory_bobbin,
                'accessory_power_cable' => $profile->accessory_power_cable,
                'accessory_foot_pedal' => $profile->accessory_foot_pedal,
                'accessory_case' => $profile->accessory_case,
                'accessory_other' => $profile->accessory_other,
                'repair_approval_limit' => $profile->repair_approval_limit,
                'intake_note' => $profile->intake_note,
            ],
        ], $history));
    }

    public function lookupTicketHistory(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $data = $request->validate([
            'serial_number' => ['required', 'string', 'max:255'],
        ]);

        return response()->json($this->ticketHistoryData($account, trim($data['serial_number'])));
    }

    public function storeTicket(Request $request, DolibarrOrderSyncService $sync): RedirectResponse
    {
        $account = $this->account($request);

        // When a photo is uploaded, the typed fields are optional (user fills in later)
        $hasPhoto = $request->hasFile('customer_photo');
        $requiredOrNullable = fn() => $hasPhoto ? ['nullable', 'string'] : ['required', 'string'];

        $data = $request->validate([
            'manufacturer_snapshot' => ['nullable', 'string', 'max:255'],
            'machine_ref_snapshot'  => array_merge($requiredOrNullable(), ['max:255']),
            'serial_number'         => array_merge($requiredOrNullable(), ['max:255']),
            'contact_name'          => array_merge($requiredOrNullable(), ['max:255']),
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'street' => ['nullable', 'string', 'max:255'],
            'zip' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:255'],
            'warranty_claimed' => ['nullable', 'boolean'],
            'accessory_presser_foot' => ['nullable', 'boolean'],
            'accessory_bobbin_case' => ['nullable', 'boolean'],
            'accessory_bobbin' => ['nullable', 'boolean'],
            'accessory_power_cable' => ['nullable', 'boolean'],
            'accessory_foot_pedal' => ['nullable', 'boolean'],
            'accessory_case' => ['nullable', 'boolean'],
            'accessory_other' => ['nullable', 'string', 'max:255'],
            'repair_approval_limit' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'error_description'     => $hasPhoto ? ['nullable', 'string'] : ['required', 'string'],
            'intake_note' => ['nullable', 'string'],
            'estimate_qty_tech' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_service_fee' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_vde' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_consumables' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'customer_photo' => ['nullable', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf', 'max:8192'],
        ]);

        $serialNumber = trim((string) ($data['serial_number'] ?? ''));
        if ($serialNumber === '') {
            $serialNumber = 'PHOTO-'.Str::upper(Str::random(8));
        }
        $contactName = trim((string) ($data['contact_name'] ?? ''));
        if ($contactName === '') {
            $contactName = $account->company_name ?: 'Portal-Kunde';
        }
        $machineRefSnapshot = trim((string) ($data['machine_ref_snapshot'] ?? ''));
        if ($machineRefSnapshot === '') {
            $machineRefSnapshot = 'Nicht angegeben';
        }
        $errorDescription = trim((string) ($data['error_description'] ?? ''));
        if ($errorDescription === '') {
            $errorDescription = 'Details siehe hochgeladenes Foto.';
        }

        [$estimateLines, $estimateTotal] = $this->buildEstimateSnapshot($data);

        $profile = CustomerMachineProfile::query()->updateOrCreate(
            [
                'dolibarr_customer_id' => $account->dolibarr_thirdparty_id,
                'serial_number' => $serialNumber,
            ],
            [
                'contact_name' => $contactName,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'street' => $data['street'] ?? null,
                'zip' => $data['zip'] ?? null,
                'city' => $data['city'] ?? null,
                'manufacturer_snapshot' => $data['manufacturer_snapshot'] ?? null,
                'machine_ref_snapshot' => $machineRefSnapshot,
                'warranty_claimed' => $request->boolean('warranty_claimed'),
                'accessory_presser_foot' => $request->boolean('accessory_presser_foot'),
                'accessory_bobbin_case' => $request->boolean('accessory_bobbin_case'),
                'accessory_bobbin' => $request->boolean('accessory_bobbin'),
                'accessory_power_cable' => $request->boolean('accessory_power_cable'),
                'accessory_foot_pedal' => $request->boolean('accessory_foot_pedal'),
                'accessory_case' => $request->boolean('accessory_case'),
                'accessory_other' => $data['accessory_other'] ?? null,
                'repair_approval_limit' => $data['repair_approval_limit'] ?? null,
                'intake_note' => $data['intake_note'] ?? null,
            ]
        );

        $machine = CustomerMachine::query()
            ->where('dolibarr_customer_id', $account->dolibarr_thirdparty_id)
            ->where('dolibarr_machine_product_id', 0)
            ->where('serial_number', $profile->serial_number)
            ->firstOrNew([
                'dolibarr_customer_id' => $account->dolibarr_thirdparty_id,
                'dolibarr_machine_product_id' => 0,
                'serial_number' => $profile->serial_number,
            ]);

        $machine->forceFill([
            'customer_name_snapshot' => $account->company_name,
            'manufacturer_snapshot' => $profile->manufacturer_snapshot,
            'machine_ref_snapshot' => $profile->machine_ref_snapshot ?: ($data['machine_ref_snapshot'] ?? 'â€”'),
        ])->save();

        $ticket = Ticket::query()->create([
            'dolibarr_customer_id' => $account->dolibarr_thirdparty_id,
            'customer_name_snapshot' => $account->company_name,
            'customer_contact_name_snapshot' => $profile->contact_name,
            'customer_email_snapshot' => $profile->email ?: $account->email,
            'customer_machine_id' => $machine->id,
            'customer_machine_profile_id' => $profile->id,
            'created_via_customer_portal' => true,
            'customer_portal_account_id' => $account->id,
            'service_enabled' => false,
            'cleaning' => false,
            'priority' => $this->supportsPriority() && $request->boolean('priority'),
            'repair_enabled' => true,
            'spare_part_order_required' => false,
            'error_description' => $errorDescription,
            'customer_photo_path' => $this->storeCustomerPhoto($request),
            'customer_portal_estimate_lines' => $estimateLines,
            'customer_portal_estimate_total' => $estimateTotal,
            'acceptance_date' => now()->toDateString(),
            'target_date' => null,
            'status' => Ticket::STATUS_OPEN,
            'sync_status' => Ticket::SYNC_PENDING,
        ]);

        try {
            $sync->ensureDraftOrder($ticket);
        } catch (Throwable $exception) {
            $ticket->markSyncError($exception->getMessage());

            return redirect()
                ->route($this->portalRouteName('tickets.show'), $ticket)
                ->with('warning', 'Ihr Ticket wurde gespeichert. Die interne Dolibarr-Synchronisierung muss noch geprueft werden.')
                ->with('auto_open_print_url', $this->portalRoute('tickets.print', $ticket));
        }

        return redirect()
            ->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Ihr Ticket wurde erstellt.')
            ->with('auto_open_print_url', $this->portalRoute('tickets.print', $ticket));
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(static::SESSION_KEY);
        $request->session()->regenerateToken();

        return redirect()->route($this->portalRouteName('home'))->with('status', 'Sie wurden abgemeldet.');
    }

    public function showTicket(Request $request, Ticket $ticket): View
    {
        $account = $this->account($request);

        if (! $this->canViewTicket($account, $ticket)) {
            abort(403);
        }

        $ticket->load(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines', 'messages.attachments']);
        $estimateLines = $ticket->customer_portal_estimate_lines ?: $this->buildEstimateSnapshot([])[0];
        $estimateTotal = $ticket->customer_portal_estimate_total;

        if ($estimateTotal === null) {
            $estimateTotal = array_reduce($estimateLines, fn (float $sum, array $line) => $sum + (float) ($line['line_total'] ?? 0), 0.0);
        }

        return view($this->portalView('tickets.show'), [
            'account' => $account,
            'ticket' => $ticket,
            'isEditable' => $this->canEditTicket($account, $ticket),
            'canSetCgStatus' => $this->canSetCgStatus($account, $ticket),
            'canMarkDone' => $this->canMarkDone($account, $ticket),
            'cgStatusOptions' => Ticket::portalCgStatusOptions(),
            'customerStatusLabel' => $this->customerVisibleStatus($ticket),
            'estimateLines' => $estimateLines,
            'estimateTotal' => $estimateTotal,
            'customerEmail' => trim((string) ($ticket->customerMachineProfile?->email
                ?: $ticket->customer_email_snapshot
                ?: $account->email
                ?: '')),
        ]);
    }

    public function updateMachineReturned(Request $request, Ticket $ticket): RedirectResponse
    {
        $account = $this->account($request);

        if (! $this->canViewTicket($account, $ticket)) {
            abort(403);
        }

        $request->validate([
            'machine_returned' => ['nullable', 'boolean'],
        ]);

        $ticket->forceFill([
            'machine_returned' => $request->boolean('machine_returned'),
        ])->save();

        return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Der Ausgabestatus der Maschine wurde aktualisiert.');
    }

    /**
     * Setzt das Ticket auf "erledigt". Nur der Status und das Erledigt-Datum ändern sich; Dolibarr wird
     * bewusst nicht angefasst (die Rechnung aktiviert weiterhin der Admin), daher bleibt der Sync offen.
     */
    public function markDone(Request $request, Ticket $ticket): RedirectResponse
    {
        $account = $this->account($request);

        abort_unless($this->canMarkDone($account, $ticket), 403);

        $ticket->forceFill([
            'status' => Ticket::STATUS_DONE,
            'completed_at' => $ticket->completed_at ?? now(),
            'sync_status' => Ticket::SYNC_PENDING,
            'sync_message' => null,
        ])->save();

        return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Das Ticket wurde auf "erledigt" gesetzt.');
    }

    public function updateCgStatus(Request $request, Ticket $ticket): RedirectResponse
    {
        $account = $this->account($request);

        abort_unless($this->canSetCgStatus($account, $ticket), 403);

        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', array_keys(Ticket::portalCgStatusOptions()))],
        ]);

        $ticket->forceFill(['status' => $data['status']])->save();

        return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Der Status wurde auf "'.$ticket->statusLabel().'" gesetzt.');
    }

    public function printTicket(Request $request, Ticket $ticket)
    {
        $account = $this->account($request);

        if (! $this->canViewTicket($account, $ticket)) {
            abort(403);
        }

        $ticket->load(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines']);
        $estimateLines = $ticket->customer_portal_estimate_lines ?: $this->buildEstimateSnapshot([])[0];
        $estimateTotal = $ticket->customer_portal_estimate_total;

        if ($estimateTotal === null) {
            $estimateTotal = array_reduce($estimateLines, fn (float $sum, array $line) => $sum + (float) ($line['line_total'] ?? 0), 0.0);
        }

        $payload = [
            'account' => $account,
            'ticket' => $ticket,
            'estimateLines' => $estimateLines,
            'estimateTotal' => $estimateTotal,
            'customerStatusLabel' => $this->customerVisibleStatus($ticket),
            'generatedAt' => now(),
        ];

        $fileName = 'geiser-ticket-'.$ticket->ticket_number.'.pdf';

        if (! class_exists(Pdf::class)) {
            return response()->view($this->portalView('tickets.print'), $payload);
        }

        $pdf = Pdf::loadView($this->portalView('tickets.print'), $payload)->setPaper('a4', 'portrait');

        return $pdf->stream($fileName);
    }

    public function generateWorkReport(Request $request, Ticket $ticket, GeiserInvoiceCalculator $invoiceCalculator)
    {
        $account = $this->account($request);

        if (! $this->canViewTicket($account, $ticket)) {
            abort(403);
        }

        $ticket->load(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines']);
        $summary = $invoiceCalculator->summarize($ticket);
        $invoiceLines = $invoiceCalculator->withCopyTexts($ticket, $summary['invoiceLines']);

        $payload = $this->buildWorkReportPayload($ticket, $invoiceLines);
        $fileName = 'arbeitsbericht-'.$ticket->ticket_number.'.pdf';

        if (! class_exists(Pdf::class)) {
            return response()->view($this->portalView('tickets.work-report'), $payload);
        }

        $pdf = Pdf::loadView($this->portalView('tickets.work-report'), $payload)->setPaper('a4', 'portrait');

        return $pdf->stream($fileName);
    }

    public function mailWorkReport(Request $request, Ticket $ticket, GeiserInvoiceCalculator $invoiceCalculator): RedirectResponse
    {
        $account = $this->account($request);

        if (! $this->canViewTicket($account, $ticket)) {
            abort(403);
        }

        $ticket->load(['customerMachine', 'customerMachineProfile', 'parts', 'serviceLines']);
        $summary = $invoiceCalculator->summarize($ticket);
        $invoiceLines = $invoiceCalculator->withCopyTexts($ticket, $summary['invoiceLines']);

        $recipientEmail = trim((string) ($ticket->customerMachineProfile?->email
            ?: $ticket->customer_email_snapshot
            ?: $account->email
            ?: ''));

        if ($recipientEmail === '') {
            return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
                ->with('warning', 'Es ist keine E-Mail-Adresse hinterlegt. Der Arbeitsbericht konnte nicht versendet werden.');
        }

        if (! class_exists(Pdf::class)) {
            return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
                ->with('warning', 'PDF-Generierung ist nicht verfuegbar.');
        }

        $payload = $this->buildWorkReportPayload($ticket, $invoiceLines);
        $fileName = 'arbeitsbericht-'.$ticket->ticket_number.'.pdf';
        $pdfBinary = Pdf::loadView($this->portalView('tickets.work-report'), $payload)
            ->setPaper('a4', 'portrait')
            ->output();

        $this->sendWorkReportByMail($ticket, $recipientEmail, $fileName, $pdfBinary);

        return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Der Arbeitsbericht wurde per E-Mail an '.$recipientEmail.' gesendet.');
    }

    public function updateTicket(Request $request, Ticket $ticket): RedirectResponse
    {
        $account = $this->account($request);

        if (! $this->canEditTicket($account, $ticket)) {
            abort(403);
        }

        $hasPhoto = $request->hasFile('customer_photo') || filled($ticket->customer_photo_path);
        $requiredOrNullable = fn () => $hasPhoto ? ['nullable', 'string'] : ['required', 'string'];

        $data = $request->validate([
            'manufacturer_snapshot' => ['nullable', 'string', 'max:255'],
            'machine_ref_snapshot' => array_merge($requiredOrNullable(), ['max:255']),
            'serial_number' => array_merge($requiredOrNullable(), ['max:255']),
            'error_description' => $hasPhoto ? ['nullable', 'string'] : ['required', 'string'],
            'contact_name' => array_merge($requiredOrNullable(), ['max:255']),
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'street' => ['nullable', 'string', 'max:255'],
            'zip' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:255'],
            'warranty_claimed' => ['nullable', 'boolean'],
            'accessory_presser_foot' => ['nullable', 'boolean'],
            'accessory_bobbin_case' => ['nullable', 'boolean'],
            'accessory_bobbin' => ['nullable', 'boolean'],
            'accessory_power_cable' => ['nullable', 'boolean'],
            'accessory_foot_pedal' => ['nullable', 'boolean'],
            'accessory_case' => ['nullable', 'boolean'],
            'accessory_other' => ['nullable', 'string', 'max:255'],
            'repair_approval_limit' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'intake_note' => ['nullable', 'string'],
            'machine_returned' => ['nullable', 'boolean'],
            'estimate_qty_tech' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_service_fee' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_vde' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'estimate_qty_consumables' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'customer_photo' => ['nullable', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf', 'max:8192'],
        ]);

        // Profil und Maschine gehören dem Kunden des Tickets, nicht dem angemeldeten Konto:
        // Cibena bearbeitet auch Il-Coccolino-Tickets.
        $customerId = (int) $ticket->dolibarr_customer_id;
        $customerName = $ticket->customer_name_snapshot ?: $account->company_name;

        $currentProfile = $ticket->customerMachineProfile;
        $currentMachine = $ticket->customerMachine;

        $serialNumber = trim((string) ($data['serial_number']
            ?? $currentProfile?->serial_number
            ?? $currentMachine?->serial_number
            ?? ''));
        if ($serialNumber === '') {
            $serialNumber = 'PHOTO-'.Str::upper(Str::random(8));
        }

        $contactName = trim((string) ($data['contact_name']
            ?? $currentProfile?->contact_name
            ?? $ticket->customer_contact_name_snapshot
            ?? ''));
        if ($contactName === '') {
            $contactName = $account->company_name ?: 'Portal-Kunde';
        }

        $machineRefSnapshot = trim((string) ($data['machine_ref_snapshot']
            ?? $currentProfile?->machine_ref_snapshot
            ?? $currentMachine?->machine_ref_snapshot
            ?? ''));
        if ($machineRefSnapshot === '') {
            $machineRefSnapshot = 'Nicht angegeben';
        }

        $manufacturerSnapshot = trim((string) ($data['manufacturer_snapshot']
            ?? $currentProfile?->manufacturer_snapshot
            ?? $currentMachine?->manufacturer_snapshot
            ?? ''));

        $errorDescription = trim((string) ($data['error_description'] ?? $ticket->error_description ?? ''));
        if ($errorDescription === '') {
            $errorDescription = 'Details siehe hochgeladenes Foto.';
        }

        [$estimateLines, $estimateTotal] = $this->buildEstimateSnapshot($data);

        $profile = CustomerMachineProfile::query()->updateOrCreate(
            [
                'dolibarr_customer_id' => $customerId,
                'serial_number' => $serialNumber,
            ],
            [
                'contact_name' => $contactName,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'street' => $data['street'] ?? null,
                'zip' => $data['zip'] ?? null,
                'city' => $data['city'] ?? null,
                'manufacturer_snapshot' => $manufacturerSnapshot !== '' ? $manufacturerSnapshot : null,
                'machine_ref_snapshot' => $machineRefSnapshot,
                'warranty_claimed' => $request->boolean('warranty_claimed'),
                'accessory_presser_foot' => $request->boolean('accessory_presser_foot'),
                'accessory_bobbin_case' => $request->boolean('accessory_bobbin_case'),
                'accessory_bobbin' => $request->boolean('accessory_bobbin'),
                'accessory_power_cable' => $request->boolean('accessory_power_cable'),
                'accessory_foot_pedal' => $request->boolean('accessory_foot_pedal'),
                'accessory_case' => $request->boolean('accessory_case'),
                'accessory_other' => $data['accessory_other'] ?? null,
                'repair_approval_limit' => $data['repair_approval_limit'] ?? null,
                'intake_note' => $data['intake_note'] ?? null,
            ]
        );

        $machine = CustomerMachine::query()
            ->where('dolibarr_customer_id', $customerId)
            ->where('dolibarr_machine_product_id', 0)
            ->where('serial_number', $serialNumber)
            ->firstOrNew([
                'dolibarr_customer_id' => $customerId,
                'dolibarr_machine_product_id' => 0,
                'serial_number' => $serialNumber,
            ]);

        // Unveränderte Seriennummer: bei der vorhandenen Maschine bleiben, sonst ginge deren
        // Dolibarr-Produktbezug verloren.
        if ($currentMachine
            && (int) $currentMachine->dolibarr_customer_id === $customerId
            && $currentMachine->serial_number === $serialNumber) {
            $machine = $currentMachine;
        }

        $machine->forceFill([
            'customer_name_snapshot' => $customerName,
            'manufacturer_snapshot' => $manufacturerSnapshot !== '' ? $manufacturerSnapshot : null,
            'machine_ref_snapshot' => $machineRefSnapshot,
        ])->save();

        $updateData = [
            'customer_machine_id' => $machine->id,
            'customer_machine_profile_id' => $profile->id,
            'customer_contact_name_snapshot' => $contactName,
            'customer_email_snapshot' => $data['email'] ?? $account->email,
            'error_description' => $errorDescription,
            'customer_portal_estimate_lines' => $estimateLines,
            'customer_portal_estimate_total' => $estimateTotal,
            'machine_returned' => $request->boolean('machine_returned'),
        ];
        if ($this->supportsPriority()) {
            $updateData['priority'] = $request->boolean('priority');
        }
        $newPhotoPath = $this->storeCustomerPhoto($request);
        if ($newPhotoPath !== null) {
            if ($ticket->customer_photo_path) {
                Storage::disk('public')->delete($ticket->customer_photo_path);
            }
            $updateData['customer_photo_path'] = $newPhotoPath;
        }
        $ticket->update($updateData);

        return redirect()->route($this->portalRouteName('tickets.show'), $ticket)
            ->with('status', 'Ihr Ticket wurde aktualisiert.');
    }

    /**
     * Upload and scan image with OCR to extract form data
     */
    public function scanTicketImage(Request $request): JsonResponse
    {
        $this->account($request); // Ensure user is logged in

        $request->validate([
            'image' => ['required', 'image', 'max:5120'], // 5MB max
        ]);

        try {
            $image = $request->file('image');
            $imagePath = $image->store('ocr-temp', 'local');
            $fullPath = Storage::disk('local')->path($imagePath);

            // Scan image with OCR
            $ocrService = new OcrService();
            $ocrResult = $ocrService->scanImage($fullPath);

            // Delete temp image
            Storage::disk('local')->delete($imagePath);

            if ($ocrResult['status'] !== 'success') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'OCR scan failed: ' . ($ocrResult['message'] ?? 'Unknown error'),
                ], 400);
            }

            // Parse OCR text into structured fields
            $parser = new OcrDataParser();
            $extracted = $parser->parseGeiserForm($ocrResult['full_text']);

            return response()->json([
                'status' => 'success',
                'extracted' => $extracted,
                'raw_text' => $ocrResult['full_text'],
            ]);
        } catch (Exception $e) {
            Log::error('OCR scan error', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'OCR scan failed: ' . $e->getMessage(),
            ], 500);
        }
    }


    private function buildWorkReportPayload(Ticket $ticket, Collection $invoiceLines): array
    {
        return [
            'ticket' => $ticket,
            'invoiceLines' => $invoiceLines,
            'manufacturer' => trim((string) ($ticket->customerMachine?->manufacturer_snapshot ?: $ticket->customerMachineProfile?->manufacturer_snapshot ?: '')),
            'machineRef' => trim((string) ($ticket->customerMachine?->machine_ref_snapshot ?: $ticket->customerMachineProfile?->machine_ref_snapshot ?: '')),
            'serialNumber' => trim((string) ($ticket->customerMachine?->serial_number ?: $ticket->customerMachineProfile?->serial_number ?: '-')),
            'generatedAt' => now(),
        ];
    }

    private function sendWorkReportByMail(Ticket $ticket, string $recipientEmail, string $fileName, string $pdfBinary): void
    {
        $fromAddress = (string) config('geiser_invoice.work_report_mail.from_address', 'info@il-coccolino.de');
        $fromName = (string) config('geiser_invoice.work_report_mail.from_name', 'Il Coccolino');
        $subject = 'Ihr Arbeitsbericht - Ticket '.$ticket->ticket_number;
        $body = "Guten Tag,\n\nanbei erhalten Sie den Arbeitsbericht zu Ihrem Service-Ticket "
            .$ticket->ticket_number.".\n\nBei Fragen stehen wir gerne zur Verfuegung.\n\nMit freundlichen Gruessen";

        try {
            Mail::raw($body, function ($message) use ($recipientEmail, $subject, $fromAddress, $fromName, $pdfBinary, $fileName): void {
                $message->to($recipientEmail)
                    ->from($fromAddress, $fromName)
                    ->subject($subject)
                    ->attachData($pdfBinary, $fileName, ['mime' => 'application/pdf']);
            });
        } catch (Throwable $exception) {
            Log::warning('Geiser-Arbeitsbericht konnte nicht per E-Mail versendet werden.', [
                'ticket_id' => $ticket->id,
                'recipient' => $recipientEmail,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Store compressed customer photo to public disk.
     * Client-side already compressed; we just store it.
     * Returns the stored path or null if no file was uploaded.
     */
    private function storeCustomerPhoto(Request $request): ?string
    {
        if (!$request->hasFile('customer_photo')) {
            return null;
        }
        $file = $request->file('customer_photo');
        return $file->store('ticket-photos', 'public');
    }
    private function optionalAccount(Request $request): ?CustomerPortalAccount
    {
        $accountId = (int) $request->session()->get(static::SESSION_KEY);

        if ($accountId <= 0) {
            return null;
        }

        return CustomerPortalAccount::query()
            ->whereKey($accountId)
            ->where('dolibarr_thirdparty_id', static::CUSTOMER_ID)
            ->where('portal_scope', static::PORTAL_SCOPE)
            ->where('is_active', true)
            ->first();
    }

    public function account(Request $request): CustomerPortalAccount
    {
        return CustomerPortalAccount::query()
            ->whereKey((int) $request->session()->get(static::SESSION_KEY))
            ->where('dolibarr_thirdparty_id', static::CUSTOMER_ID)
            ->where('portal_scope', static::PORTAL_SCOPE)
            ->where('is_active', true)
            ->firstOrFail();
    }

    protected function findPortalAccountByEmail(string $email): ?CustomerPortalAccount
    {
        return CustomerPortalAccount::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])
            ->where('dolibarr_thirdparty_id', static::CUSTOMER_ID)
            ->where('portal_scope', static::PORTAL_SCOPE)
            ->where('is_active', true)
            ->first();
    }

    protected function usablePortalMagicLink(string $token): ?CustomerPortalMagicLink
    {
        $magicLink = CustomerPortalMagicLink::query()
            ->with('account')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (
            ! $magicLink
            || ! $magicLink->isUsable()
            || ! $magicLink->account?->is_active
            || ! $this->accountMatchesPortalScope($magicLink->account)
            || (int) $magicLink->account->dolibarr_thirdparty_id !== static::CUSTOMER_ID
        ) {
            return null;
        }

        return $magicLink;
    }

    protected function accountMatchesPortalScope(CustomerPortalAccount $account): bool
    {
        return $account->portal_scope === static::PORTAL_SCOPE;
    }

    /**
     * @return array<int>
     */
    protected function customerIdsForPortal(CustomerPortalAccount $account): array
    {
        return [(int) $account->dolibarr_thirdparty_id];
    }

    /**
     * Hook for portal-specific ticket exclusions (e.g. Cibena hides THSS-flagged tickets).
     * Geiser applies no additional restriction here.
     *
     * @param Builder<Ticket> $query
     * @return Builder<Ticket>
     */
    protected function applyPortalVisibility(Builder $query): Builder
    {
        return $query;
    }

    /**
     * Lieferkosten erfasst und berechnet nur das Cibena-Portal (und der Admin).
     */
    protected function supportsDeliveryCosts(): bool
    {
        return false;
    }

    /**
     * Hook for portal-specific exclusions of machine profiles (Cibena hides profiles of machines
     * that carry THSS tickets). Geiser applies no additional restriction here.
     *
     * @param Builder<CustomerMachineProfile> $query
     * @return Builder<CustomerMachineProfile>
     */
    protected function applyProfileVisibility(Builder $query): Builder
    {
        return $query;
    }

    /**
     * Das Kennzeichen "Hohe Prioritaet" gibt es nur im Geiser-Portal (Cibena ueberschreibt auf false).
     */
    protected function supportsPriority(): bool
    {
        return true;
    }

    public function canViewTicket(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        if (! in_array((int) $ticket->dolibarr_customer_id, $this->customerIdsForPortal($account), true)) {
            return false;
        }

        return $this->applyPortalVisibility(Ticket::query()->whereKey($ticket->getKey()))->exists();
    }

    protected function canEditTicket(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        return $this->canViewTicket($account, $ticket);
    }

    /**
     * Nur das Geiser-Portal setzt "bei CG" / "an TH übergeben"; Cibena überschreibt das mit false.
     */
    protected function canSetCgStatus(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        return $this->canViewTicket($account, $ticket) && $ticket->portalMayChangeCgStatus();
    }

    /**
     * Nur das Geiser-Portal darf Tickets auf "erledigt" setzen; Cibena überschreibt das mit false.
     */
    protected function canMarkDone(CustomerPortalAccount $account, Ticket $ticket): bool
    {
        return $this->canViewTicket($account, $ticket) && $ticket->portalMayMarkDone();
    }

    private function customerVisibleStatus(Ticket $ticket): string
    {
        // intern erledigt ist fÃ¼r Kunden nicht sichtbar â†’ bleibt "in Bearbeitung"
        if ($ticket->status === Ticket::STATUS_INTERNALLY_DONE) {
            return 'in Bearbeitung';
        }
        return $ticket->statusLabel();
    }

    private function ticketHistoryData(CustomerPortalAccount $account, string $serialNumber): array
    {
        $customerIds = $this->customerIdsForPortal($account);
        $tickets = $this->applyPortalVisibility(Ticket::query()->whereIn('dolibarr_customer_id', $customerIds))
            ->where(function ($query) use ($serialNumber): void {
                $query->whereHas('customerMachineProfile', function ($profileQuery) use ($serialNumber): void {
                    $profileQuery->where('serial_number', $serialNumber);
                })->orWhereHas('customerMachine', function ($machineQuery) use ($serialNumber): void {
                    $machineQuery->where('serial_number', $serialNumber);
                });
            })
            ->with(['customerMachine', 'customerMachineProfile'])
            ->orderByDesc('acceptance_date')
            ->orderByDesc('created_at')
            ->get();

        $lastTicket = $tickets->first();

        return [
            'history' => [
                'serial_number' => $serialNumber,
                'count' => $tickets->count(),
                'last_acceptance_date' => $lastTicket?->acceptance_date?->format('d.m.Y'),
                'tickets' => $tickets->map(fn (Ticket $ticket): array => [
                    'ticket_number' => $ticket->ticket_number,
                    'status_label' => $this->customerVisibleStatus($ticket),
                    'acceptance_date' => $ticket->acceptance_date?->format('d.m.Y'),
                    'created_at' => $ticket->created_at?->format('d.m.Y H:i'),
                    'machine_label' => $ticket->customerMachine?->displayName()
                        ?: trim(($ticket->customerMachineProfile?->manufacturer_snapshot ? $ticket->customerMachineProfile->manufacturer_snapshot.' / ' : '').($ticket->customerMachineProfile?->machine_ref_snapshot ?: '-')),
                    'contact_name' => $ticket->customerMachineProfile?->contact_name ?: $ticket->customer_contact_name_snapshot ?: '-',
                    'created_via_customer_portal' => (bool) $ticket->created_via_customer_portal,
                    'url' => $this->portalRoute('tickets.show', $ticket),
                ])->all(),
            ],
        ];
    }

    private function buildEstimateSnapshot(array $data): array
    {
        $lines = [];
        $total = 0.0;

        foreach (self::ESTIMATE_DEFINITIONS as $field => $meta) {
            $qty = max(0, (float) ($data[$field] ?? self::ESTIMATE_DEFAULT_QUANTITIES[$field] ?? 0));
            $lineTotal = $qty * (float) $meta['unit_price'];
            $total += $lineTotal;

            $lines[] = [
                'key' => $field,
                'label' => $meta['label'],
                'hint' => $meta['hint'],
                'quantity' => round($qty, 2),
                'unit_price' => round((float) $meta['unit_price'], 2),
                'line_total' => round($lineTotal, 2),
            ];
        }

        return [$lines, round($total, 2)];
    }
}
