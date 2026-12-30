<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('payment_core_gateway_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_key', 64)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('mode', 8)->default('test');
            // Encrypted JSON: {"test": {...}, "live": {...}}.
            $table->text('credentials')->nullable();
            $table->json('payment_methods')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_healthy')->nullable();
            $table->string('last_test_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_core_gateway_configurations');
    }
};
