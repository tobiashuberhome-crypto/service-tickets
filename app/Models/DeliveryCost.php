<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryCost extends Model
{
    protected $fillable = [
        'dolibarr_customer_id',
        'ticket_id',
        'delivered_on',
        'description',
        'amount_gross',
        'vat_rate',
        'billing_month',
        'is_active',
        'monthly_invoice_id',
        'created_by_portal',
    ];

    protected $casts = [
        'dolibarr_customer_id' => 'integer',
        'delivered_on' => 'date',
        'amount_gross' => 'float',
        'vat_rate' => 'float',
        'is_active' => 'boolean',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function monthlyInvoice(): BelongsTo
    {
        return $this->belongsTo(MonthlyInvoice::class);
    }

    public function isBilled(): bool
    {
        return $this->monthly_invoice_id !== null;
    }

    public function creatorLabel(): string
    {
        return $this->created_by_portal === null ? 'Admin' : ucfirst($this->created_by_portal);
    }

    /**
     * THSS-Tickets sind für alle externen Belege tabu - Lieferkosten dazu ebenfalls.
     *
     * @param Builder<DeliveryCost> $query
     * @return Builder<DeliveryCost>
     */
    public function scopeWithoutThss(Builder $query): Builder
    {
        return $query->whereDoesntHave('ticket', fn (Builder $ticket) => $ticket->where('thss', true));
    }

    /**
     * Bindet alle aktivierten, noch offenen Lieferkosten des Kunden und Monats an die Rechnung.
     * Ein einziges UPDATE, damit kein Eintrag auf zwei Rechnungen landen kann.
     */
    public static function claimFor(MonthlyInvoice $invoice): void
    {
        static::query()
            ->withoutThss()
            ->where('dolibarr_customer_id', $invoice->dolibarr_customer_id)
            ->where('billing_month', $invoice->month_key)
            ->where('is_active', true)
            ->whereNull('monthly_invoice_id')
            ->update(['monthly_invoice_id' => $invoice->id]);
    }
}
