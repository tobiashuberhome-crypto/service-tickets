@extends('layouts.customer-portal-cibena')

@section('content')
    <div class="page-header">
        <div>
            <h1>Meine Tickets</h1>
            <p class="muted">{{ $account->company_name }} @if ($account->dolibarr_customer_code)  -  Kundennummer {{ $account->dolibarr_customer_code }} @endif  -  Dolibarr-ID {{ $account->dolibarr_thirdparty_id }}</p>
        </div>
        <div class="button-row">
			<a href="{{ route('cibena-portal.monthly-invoices') }}" class="btn secondary">Monatsrechnungen</a>
            <a class="btn secondary" href="{{ route('cibena-portal.history') }}">Historie suchen</a>
            <a class="btn" href="{{ route('cibena-portal.tickets.create') }}">Neues Ticket erfassen</a>
        </div>
    </div>

    <div class="panel panel-body stack">
        <div class="grid grid-2">
            <div>
                <label>Fester Kunde aus Dolibarr</label>
                <input value="{{ $account->company_name }}" readonly>
            </div>
            <div>
                <label>Kundennummer</label>
                <input value="{{ $account->dolibarr_customer_code ?: 'ID '.$account->dolibarr_thirdparty_id }}" readonly>
            </div>
        </div>
    </div>

    <form class="panel panel-body" method="get" action="{{ route('cibena-portal.dashboard') }}">
        <label class="check-row">
            <input type="checkbox" name="hide_returned" value="1" @checked($hideReturned) onchange="this.form.submit()">
            Ausgegebene Maschinen ausblenden
        </label>
    </form>

    <div class="panel panel-body">
        @if ($tickets->isEmpty())
            <p class="muted">Es wurden noch keine Tickets ueber das Cibena-Serviceportal erstellt.</p>
        @else
            <form id="dashboard-selection-form" method="post" action="{{ route('cibena-portal.monthly-invoice') }}" class="button-row" style="margin-bottom: 1rem; align-items: center;">
                @csrf
                <label class="muted">
                    Rechnungsmonat
                    <input type="month" name="invoice_month" value="{{ now()->format('Y-m') }}">
                </label>
                <button class="btn" type="submit">Monatsrechnung erstellen</button>
                <span class="muted">Ticket(s) links markieren, dann die Monatsrechnung erstellen.</span>
            </form>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th style="width: 30px;">
                            <input type="checkbox" id="dashboard-select-all" title="Alle Tickets markieren" aria-label="Alle Tickets markieren">
                        </th>
                        <th>Ticket</th>
                        <th>Status</th>
                        <th>Seriennummer</th>
                        <th>Maschine</th>
                        <th>Ansprechpartner</th>
                        <th>Erstellt</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($tickets as $ticket)
                        <tr>
                            <td>
                                <input type="checkbox" class="dashboard-ticket-checkbox" name="ticket_ids[]" value="{{ $ticket->id }}" form="dashboard-selection-form" aria-label="Ticket {{ $ticket->ticket_number }} markieren">
                            </td>
                            <td>
                                <a href="{{ route('cibena-portal.tickets.show', $ticket) }}">{{ $ticket->ticket_number }}</a>
                                @if (!$ticket->created_via_customer_portal)
                                    <span class="badge bg-info">vom Techniker erstellt</span>
                                @endif
                                @if ($ticket->machine_returned)
                                    <span class="badge" style="background:#16a34a; color:#fff;">✓ Ausgegeben</span>
                                @endif
                                @foreach ($ticket->monthlyInvoiceLabels as $label)
    								<span class="badge" style="background:#7c3aed; color:#fff; font-size:.75em;">💰 {{ $label }}</span>
								@endforeach
                            </td>
                            <td>{{ $customerStatusLabels[$ticket->id] ?? $ticket->statusLabel() }}</td>
                            <td>{{ $ticket->customerMachineProfile?->serial_number ?: $ticket->customerMachine?->serial_number ?: '-' }}</td>
                            <td>{{ $ticket->customerMachine?->displayName() }}</td>
                            <td>{{ $ticket->customerMachineProfile?->contact_name ?: $ticket->customer_contact_name_snapshot ?: '-' }}</td>
                            <td>{{ $ticket->created_at?->format('d.m.Y H:i') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($tickets->isNotEmpty())
        <div class="panel panel-body" style="margin-top: 2rem;">
            <div class="page-header" style="margin-bottom: 1rem;">
                <div>
                    <h2>Tickets nach Monat</h2>
                    <p class="muted">Ãœbersicht der Tickets gruppiert nach Annahme-/Erstellungsmonat.</p>
                </div>
                <div class="button-row">
                    <form id="month-selection-form" method="post" action="{{ route('cibena-portal.monthly-invoice') }}">
                        @csrf
                        <label class="muted">
                            Rechnungsmonat
                            <input type="month" name="invoice_month" value="{{ now()->format('Y-m') }}">
                        </label>
                        <button class="btn" type="submit">Monatsrechnung erstellen</button>
                    </form>
                </div>
            </div>

            @foreach ($monthGroups as $month)
                <div style="margin-bottom: 1.5rem;">
                    <h3 style="margin: 0 0 .75rem;">{{ $month['label'] }}</h3>
                    <div class="table-wrap">
                        <table>
                            <thead>
                            <tr>
                                <th style="width: 30px;"></th>
                                <th>Ticket</th>
                                <th>Status</th>
                                <th>Seriennummer</th>
                                <th>Maschine</th>
                                <th>Ansprechpartner</th>
                                <th>Erstellt</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($month['tickets'] as $ticket)
                                <tr>
                                    <td>
                                        <input type="checkbox" name="ticket_ids[]" value="{{ $ticket->id }}" form="month-selection-form">
                                    </td>
                                    <td>
                                        <a href="{{ route('cibena-portal.tickets.show', $ticket) }}">{{ $ticket->ticket_number }}</a>
                                        @if ($ticket->machine_returned)
                                            <span class="badge" style="background:#16a34a; color:#fff;">✓ Ausgegeben</span>
                                        @endif
                                        @foreach ($ticket->monthlyInvoiceLabels as $label)
    										<span class="badge" style="background:#7c3aed; color:#fff; font-size:.75em;">💰 {{ $label }}</span>
										@endforeach
                                    </td>
                                    <td>{{ $customerStatusLabels[$ticket->id] ?? $ticket->statusLabel() }}</td>
                                    <td>{{ $ticket->customerMachineProfile?->serial_number ?: $ticket->customerMachine?->serial_number ?: '-' }}</td>
                                    <td>{{ $ticket->customerMachine?->displayName() }}</td>
                                    <td>{{ $ticket->customerMachineProfile?->contact_name ?: $ticket->customer_contact_name_snapshot ?: '-' }}</td>
                                    <td>{{ $ticket->created_at?->format('d.m.Y H:i') }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

@push('scripts')
<script>
(() => {
            const all = document.getElementById('dashboard-select-all');
            const boxes = Array.from(document.querySelectorAll('.dashboard-ticket-checkbox'));
            const form = document.getElementById('dashboard-selection-form');
            if (!all || !form) return;
            all.addEventListener('change', () => boxes.forEach(box => { box.checked = all.checked; }));
            boxes.forEach(box => box.addEventListener('change', () => {
                all.checked = boxes.every(b => b.checked);
            }));
            form.addEventListener('submit', event => {
                if (!boxes.some(b => b.checked)) {
                    event.preventDefault();
                    alert('Bitte mindestens ein Ticket markieren.');
                }
            });
        })();
</script>
@endpush
@endsection
