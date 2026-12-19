@extends('layouts.customer-portal-cibena')

@section('content')
<div class="page-header">
    <div>
        <h1>Lieferkosten</h1>
        <p class="muted">{{ $account->company_name }}</p>
    </div>
</div>

@include('delivery-costs.partials.list', ['routePrefix' => 'cibena-portal.delivery-costs.', 'isAdmin' => false])
@endsection
