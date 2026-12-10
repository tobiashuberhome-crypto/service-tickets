<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Ticket extends Model
{
    use HasFactory;

    // Vorstufen, die im Geiser-Portal gesetzt werden (Cibena liest nur, Admin darf alles).
    public const STATUS_AT_CG = 'at_cg';
    public const STATUS_HANDED_TO_TH = 'handed_to_th';

    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_INTERNALLY_DONE = 'internally_done';
    public const STATUS_DONE = 'done';
    public const STATUS_DELIVERED = 'delivered';

    public const SYNC_PENDING = 'pending';
    public const SYNC_SYNCED = 'synced';
    public const SYNC_ERROR = 'error';

    protected $fillable = [
        'ticket_number',
        'dolibarr_order_id',
        'dolibarr_order_ref',
        'dolibarr_invoice_id',
        'dolibarr_invoice_ref',
        'dolibarr_customer_id',
        'customer_name_snapshot',
        'customer_contact_name_snapshot',
        'customer_email_snapshot',
        'customer_machine_id',
        'customer_machine_profile_id',
        'created_via_customer_portal',
        'customer_portal_account_id',
        'service_enabled',
        'repair_enabled',
        'spare_part_order_required',
        'customer_portal_estimate_lines',
        'customer_portal_estimate_total',
        'error_description',
        'technician_note',
        'customer_photo_path',
        'acceptance_date',
        'target_date',
        'target_sort_order',
        'status',
        'sync_status',
        'sync_message',
        'completed_at',
        'machine_returned',
        'cleaning',
        'thss',
        'priority',
    ];

    protected $casts = [
        'service_enabled' => 'boolean',
        'repair_enabled' => 'boolean',
        'spare_part_order_required' => 'boolean',
        'created_via_customer_portal' => 'boolean',
        'customer_portal_estimate_lines' => 'array',
        'customer_portal_estimate_total' => 'decimal:2',
        'acceptance_date' => 'date',
        'target_date' => 'date',
        'completed_at' => 'datetime',
        'machine_returned' => 'boolean',
        'cleaning' => 'boolean',
        'thss' => 'boolean',
        'priority' => 'boolean',
        'dolibarr_invoice_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Ticket $ticket): void {
            if (blank($ticket->ticket_number)) {
                $ticket->ticket_number = 'T-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(4));
            }
        });
    }

    public function customerMachine(): BelongsTo
    {
        return $this->belongsTo(CustomerMachine::class);
    }

    public function customerMachineProfile(): BelongsTo
    {
        return $this->belongsTo(CustomerMachineProfile::class);
    }

    public function customerPortalAccount(): BelongsTo
    {
        return $this->belongsTo(CustomerPortalAccount::class);
    }

    public function parts(): HasMany
    {
        return $this->hasMany(TicketPart::class);
    }

    public function serviceLines(): HasMany
    {
        return $this->hasMany(TicketServiceLine::class);
    }

    public function syncLogs(): HasMany
    {
        return $this->hasMany(SyncLog::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('created_at');
    }

    public function monthlyInvoices(): BelongsToMany
    {
        return $this->belongsToMany(MonthlyInvoice::class, 'monthly_invoice_ticket')
            ->withTimestamps();
    }

    public function deliveryNotes(): BelongsToMany
    {
        return $this->belongsToMany(DeliveryNote::class, 'delivery_note_ticket')
            ->withTimestamps();
    }

    public function getMonthlyInvoiceLabelsAttribute(): array
    {
        $latestInvoice = $this->monthlyInvoices()
            ->where('portal_scope', '!=', MonthlyInvoice::SCOPE_TH_SERVICES)
            ->orderBy('invoice_year', 'desc')
            ->orderBy('invoice_month', 'desc')
            ->orderBy('sequence_number', 'desc')
            ->first();

        return $latestInvoice ? [$latestInvoice->invoice_label] : [];
    }

    public function statusLabel(): string
    {
        return self::statusOptions()[$this->status] ?? $this->status;
    }

    public function syncStatusLabel(): string
    {
        return [
            self::SYNC_PENDING => 'ausstehend',
            self::SYNC_SYNCED => 'synchronisiert',
            self::SYNC_ERROR => 'Fehler',
        ][$this->sync_status] ?? $this->sync_status;
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_AT_CG => 'bei CG',
            self::STATUS_HANDED_TO_TH => 'an TH übergeben',
            self::STATUS_OPEN => 'offen',
            self::STATUS_IN_PROGRESS => 'in Bearbeitung',
            self::STATUS_INTERNALLY_DONE => 'intern erledigt',
            self::STATUS_DONE => 'erledigt',
            self::STATUS_DELIVERED => 'geliefert',
        ];
    }

    /**
     * Die beiden Status, die das Geiser-Portal setzen darf.
     *
     * @return array<string, string>
     */
    public static function portalCgStatusOptions(): array
    {
        return array_intersect_key(self::statusOptions(), [
            self::STATUS_AT_CG => true,
            self::STATUS_HANDED_TO_TH => true,
        ]);
    }

    /**
     * Das Portal darf den Status nur in der Vorphase ändern; sobald das Ticket in Arbeit ist
     * (in Bearbeitung und später), liegt der Status allein beim Admin.
     */
    public function portalMayChangeCgStatus(): bool
    {
        return in_array($this->status, [self::STATUS_AT_CG, self::STATUS_HANDED_TO_TH, self::STATUS_OPEN], true);
    }

    /**
     * Das Portal darf ein Ticket jederzeit auf "erledigt" setzen, solange es nicht schon erledigt
     * oder geliefert ist. Dolibarr bleibt dabei unberührt (Rechnung aktiviert der Admin).
     */
    public function portalMayMarkDone(): bool
    {
        return ! $this->isDone();
    }

    public function isDone(): bool
    {
        return in_array($this->status, [self::STATUS_DONE, self::STATUS_DELIVERED], true);
    }

    public function markSyncError(string $message): void
    {
        $this->forceFill([
            'sync_status' => self::SYNC_ERROR,
            'sync_message' => Str::limit($message, 500),
        ])->save();
    }

    public function markSynced(?Carbon $completedAt = null): void
    {
        $this->forceFill([
            'sync_status' => self::SYNC_SYNCED,
            'sync_message' => null,
            'completed_at' => $completedAt ?? $this->completed_at,
        ])->save();
    }
}
