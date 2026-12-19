{{-- Lieferkosten-Zeilen der Monatsrechnung (Spalten wie die Ticket-Tabelle). --}}
@foreach ($deliveryRows ?? [] as $deliveryRow)
    <tr>
        <td>{{ $deliveryRow['ticket_ref'] }}</td>
        <td colspan="2">Lieferkosten {{ $deliveryRow['date'] }}: {{ $deliveryRow['description'] }}</td>
        <td class="amount">{{ number_format((float) $deliveryRow['vat_amount'], 2, ',', '.') }} EUR</td>
        <td class="amount"><strong>{{ number_format((float) $deliveryRow['total'], 2, ',', '.') }} EUR</strong></td>
    </tr>
@endforeach
