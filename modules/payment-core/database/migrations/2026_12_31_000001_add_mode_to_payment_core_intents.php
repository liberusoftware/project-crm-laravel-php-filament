<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('payment_core_intents', function (Blueprint $table): void {
            // The gateway mode the payment was taken in: its refunds use that mode's credentials.
            $table->string('mode', 8)->nullable()->after('provider_key');
        });
    }

    public function down(): void
    {
        Schema::table('payment_core_intents', function (Blueprint $table): void {
            $table->dropColumn('mode');
        });
    }
};
