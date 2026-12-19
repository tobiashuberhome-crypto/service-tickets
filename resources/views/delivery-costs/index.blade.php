@extends('layouts.app')

@section('content')
<div class="page-header">
    <div>
        <h1>Lieferkosten</h1>
        <p class="muted">Erfassen und für die Monatsrechnung aktivieren. Gilt nicht für die THSS-Rechnung.</p>
    </div>
</div>

@include('delivery-costs.partials.list', ['routePrefix' => 'delivery-costs.', 'isAdmin' => true])
@endsection
