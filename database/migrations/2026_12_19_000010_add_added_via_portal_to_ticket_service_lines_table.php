<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_service_lines', function (Blueprint $table): void {
            // Im Portal erfasste Leistungen dürfen beim Speichern im Admin nicht wegfallen.
            $table->boolean('added_via_portal')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_service_lines', function (Blueprint $table): void {
            $table->dropColumn('added_via_portal');
        });
    }
};
