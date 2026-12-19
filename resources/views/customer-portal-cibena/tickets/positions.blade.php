{{-- Leistungen und Ersatzteile erfassen, solange das Ticket noch offen und nicht abgerechnet ist. --}}
<div class="panel panel-body stack">
    <h3>Leistungen und Ersatzteile</h3>
    <p class="muted">Bitte alles erfassen, bevor Sie das Ticket als erledigt markieren. Danach sind die Positionen gesperrt.</p>

    <h4>Leistungen</h4>
    @if ($ticket->serviceLines->isEmpty())
        <p class="muted">Noch keine Leistungen erfasst.</p>
    @else
        <div class="table-wrap">
            <table style="width: 100%;">
                <thead>
                <tr><th>Leistung</th><th>Menge</th><th>Preis je Einheit</th><th></th></tr>
                </thead>
                <tbody>
                @foreach ($ticket->serviceLines as $line)
                    <tr>
                        <td>{{ $line->label_snapshot }}</td>
                        <td>
                            @if ($line->dolibarr_order_line_id)
                                {{ number_format((float) $line->quantity, 2, ',', '.') }}
                            @else
                                <form method="post" action="{{ route('cibena-portal.tickets.service-lines.update', [$ticket, $line]) }}" class="button-row">
                                    @csrf
                                    @method('PUT')
                                    <input style="width: 90px;" type="number" name="quantity" value="{{ number_format((float) $line->quantity, 2, '.', '') }}" min="0.01" max="100" step="0.01" aria-label="Menge">
                                    <button class="btn secondary btn-sm" type="submit">Speichern</button>
                                </form>
                            @endif
                        </td>
                        <td>{{ number_format((float) $line->sales_price_snapshot, 2, ',', '.') }} €</td>
                        <td>
                            @unless ($line->dolibarr_order_line_id)
                                <form method="post" action="{{ route('cibena-portal.tickets.service-lines.destroy', [$ticket, $line]) }}" onsubmit="return confirm('Leistung entfernen?');">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn secondary btn-sm" type="submit">Entfernen</button>
                                </form>
                            @endunless
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($serviceDefaults->isNotEmpty())
        <form method="post" action="{{ route('cibena-portal.tickets.service-lines.store', $ticket) }}" class="button-row">
            @csrf
            <select name="service_default_id" aria-label="Leistung" required>
                @foreach ($serviceDefaults as $default)
                    <option value="{{ $default->id }}">{{ $default->label ?: $default->product_ref }}</option>
                @endforeach
            </select>
            <input style="width: 90px;" type="number" name="quantity" value="1.00" min="0.01" max="100" step="0.01" aria-label="Menge">
            <button class="btn" type="submit">Leistung hinzufügen</button>
        </form>
    @endif

    <h4>Ersatzteile</h4>
    @if ($ticket->parts->isEmpty())
        <p class="muted">Noch keine Ersatzteile erfasst.</p>
    @else
        <div class="table-wrap">
            <table style="width: 100%;">
                <thead>
                <tr><th>Artikelnummer</th><th>Bezeichnung</th><th>Menge</th><th>Preis je Einheit</th><th></th></tr>
                </thead>
                <tbody>
                @foreach ($ticket->parts as $part)
                    <tr>
                        <td>{{ $part->part_ref_snapshot }}</td>
                        <td>{{ $part->label_snapshot }}</td>
                        <td>{{ number_format((float) $part->quantity, 2, ',', '.') }} {{ $part->unit_snapshot }}</td>
                        <td>{{ number_format((float) $part->sales_price_snapshot, 2, ',', '.') }} €</td>
                        <td>
                            @unless ($part->dolibarr_order_line_id)
                                <form method="post" action="{{ route('cibena-portal.tickets.parts.destroy', [$ticket, $part]) }}" onsubmit="return confirm('Ersatzteil entfernen?');">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn secondary btn-sm" type="submit">Entfernen</button>
                                </form>
                            @endunless
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <form method="post" action="{{ route('cibena-portal.tickets.parts.store', $ticket) }}" class="button-row">
        @csrf
        <input name="code" list="cibena-parts" placeholder="Artikelnummer, Barcode oder Name suchen" aria-label="Ersatzteil" required>
        <datalist id="cibena-parts">
            @foreach ($spareParts as $sparePart)
                <option value="{{ $sparePart->part_ref }}">{{ $sparePart->label }}</option>
            @endforeach
        </datalist>
        <input style="width: 90px;" type="number" name="quantity" value="1.00" min="0.01" max="100" step="0.01" aria-label="Stück">
        <button class="btn" type="submit">Ersatzteil hinzufügen</button>
    </form>

    <details>
        <summary>Position von Hand erfassen</summary>
        <form method="post" action="{{ route('cibena-portal.tickets.manual-lines.store', $ticket) }}" class="details-body stack">
            @csrf
            <div class="grid grid-4">
                <div>
                    <label for="manual_part_ref">Ref</label>
                    <input id="manual_part_ref" name="manual_lines[0][part_ref]" required>
                </div>
                <div>
                    <label for="manual_label">Bezeichnung</label>
                    <input id="manual_label" name="manual_lines[0][label]" required>
                </div>
                <div>
                    <label for="manual_quantity">Menge</label>
                    <input id="manual_quantity" type="number" name="manual_lines[0][quantity]" value="1.00" min="0.01" max="100" step="0.01" required>
                </div>
                <div>
                    <label for="manual_price">Preis je Einheit (brutto)</label>
                    <input id="manual_price" type="number" name="manual_lines[0][sales_price]" min="0" max="999999.99" step="0.01" required>
                </div>
            </div>
            <label class="check-row"><input type="checkbox" name="manual_lines[0][no_discount]" value="1"> kein Rabatt</label>
            <div class="button-row">
                <button class="btn" type="submit">Position hinzufügen</button>
            </div>
        </form>
    </details>
</div>
