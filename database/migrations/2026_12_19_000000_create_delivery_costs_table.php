<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_costs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('dolibarr_customer_id')->index(); // Rechnungsempfaenger
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->date('delivered_on');
            $table->string('description');
            $table->decimal('amount_gross', 10, 2);
            $table->decimal('vat_rate', 5, 2)->default(19);
            $table->string('billing_month', 7); // Y-m
            $table->boolean('is_active')->default(false);
            $table->foreignId('monthly_invoice_id')->nullable()->constrained('monthly_invoices')->nullOnDelete();
            $table->string('created_by_portal')->nullable(); // null = Admin, sonst Portal-Bereich
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_costs');
    }
};
