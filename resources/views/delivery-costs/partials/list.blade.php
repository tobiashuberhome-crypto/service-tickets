{{--
    Liste und Erfassung der Lieferkosten, gemeinsam für Admin und Cibena.
    Erwartet: $costs, $tickets, $routePrefix, $isAdmin; im Admin zusätzlich $customers und $defaultCustomerId.
--}}
<form class="panel panel-body" method="post" action="{{ route($routePrefix.'store') }}">
    @csrf
    <h2 style="margin-top: 0;">Neu erfassen</h2>
    <div class="grid grid-3">
        <div>
            <label for="delivered_on">Lieferdatum</label>
            <input type="date" id="delivered_on" name="delivered_on" value="{{ old('delivered_on', now()->format('Y-m-d')) }}" required>
        </div>
        <div>
            <label for="amount_gross">Betrag brutto (EUR, inkl. 19 % MwSt.)</label>
            <input type="number" id="amount_gross" name="amount_gross" step="0.01" min="0.01" value="{{ old('amount_gross') }}" required>
        </div>
        <div>
            <label for="billing_month">Rechnungsmonat</label>
            <input type="month" id="billing_month" name="billing_month" value="{{ old('billing_month', now()->format('Y-m')) }}">
        </div>
        <div>
            <label for="description">Beschreibung</label>
            <input id="description" name="description" maxlength="255" value="{{ old('description') }}" required>
        </div>
        <div>
            <label for="ticket_id">Ticket (optional)</label>
            <select id="ticket_id" name="ticket_id">
                <option value="">ohne Ticket</option>
                @foreach ($tickets as $ticket)
                    <option value="{{ $ticket->id }}" @selected((int) old('ticket_id') === $ticket->id)>{{ $ticket->ticket_number }} - {{ $ticket->customer_name_snapshot }}</option>
                @endforeach
            </select>
        </div>
        @if ($isAdmin)
            <div>
                <label for="dolibarr_customer_id">Rechnung an</label>
                <select id="dolibarr_customer_id" name="dolibarr_customer_id" required>
                    @foreach ($customers as $customerId => $customerName)
                        <option value="{{ $customerId }}" @selected((int) old('dolibarr_customer_id', $defaultCustomerId) === (int) $customerId)>{{ $customerName }}</option>
                    @endforeach
                </select>
            </div>
        @endif
    </div>
    <div class="button-row" style="margin-top: 1rem;">
        <button class="btn" type="submit">Speichern</button>
    </div>
</form>

<div class="panel panel-body">
    <p class="muted">Nur aktivierte Einträge kommen auf die Monatsrechnung des gewählten Monats.</p>

    @if ($costs->isEmpty())
        <p class="muted">Noch keine Lieferkosten erfasst.</p>
    @else
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Lieferdatum</th>
                    <th>Beschreibung</th>
                    <th>Ticket</th>
                    @if ($isAdmin)
                        <th>Rechnung an</th>
                    @endif
                    <th>Betrag brutto</th>
                    <th>Erfasst von</th>
                    <th>Monatsrechnung</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($costs as $cost)
                    <tr>
                        <td>{{ $cost->delivered_on->format('d.m.Y') }}</td>
                        <td>{{ $cost->description }}</td>
                        <td>{{ $cost->ticket?->ticket_number ?? '-' }}</td>
                        @if ($isAdmin)
                            <td>{{ $customers[$cost->dolibarr_customer_id] ?? $cost->dolibarr_customer_id }}</td>
                        @endif
                        <td style="white-space: nowrap;">{{ number_format($cost->amount_gross, 2, ',', '.') }} EUR</td>
                        <td>{{ $cost->creatorLabel() }}</td>
                        <td>
                            @if ($cost->isBilled())
                                <span class="badge" style="background:#7c3aed; color:#fff;">abgerechnet {{ $cost->monthlyInvoice?->invoice_number }}</span>
                            @else
                                <form method="post" action="{{ route($routePrefix.'activation', $cost) }}" class="button-row">
                                    @csrf
                                    @method('PUT')
                                    <input type="month" name="billing_month" value="{{ $cost->billing_month }}" aria-label="Rechnungsmonat" required>
                                    <input type="hidden" name="is_active" value="{{ $cost->is_active ? 0 : 1 }}">
                                    @if ($cost->is_active)
                                        <span class="badge" style="background:#16a34a; color:#fff;">aktiv</span>
                                        <button class="btn secondary btn-sm" type="submit">Deaktivieren</button>
                                    @else
                                        <button class="btn btn-sm" type="submit">Aktivieren</button>
                                    @endif
                                </form>
                            @endif
                        </td>
                        <td>
                            @if ($cost->isBilled())
                                @if ($isAdmin)
                                    <form method="post" action="{{ route($routePrefix.'release', $cost) }}" onsubmit="return confirm('Eintrag von der Rechnung lösen? Die erneut heruntergeladene Rechnung enthält ihn dann nicht mehr.');">
                                        @csrf
                                        <button class="btn secondary btn-sm" type="submit">Freigeben</button>
                                    </form>
                                @endif
                            @elseif ($isAdmin || $cost->created_by_portal !== null)
                                <form method="post" action="{{ route($routePrefix.'destroy', $cost) }}" onsubmit="return confirm('Eintrag löschen?');">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn secondary btn-sm" type="submit">Löschen</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div style="margin-top: 1rem;">{{ $costs->links() }}</div>
    @endif
</div>
