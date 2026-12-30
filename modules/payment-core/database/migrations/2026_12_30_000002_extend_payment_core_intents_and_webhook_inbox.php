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
            $table->string('payable_type')->nullable();
            $table->string('payable_id')->nullable();
            $table->string('provider_checkout_id')->nullable()->index();
            $table->string('customer_reference')->nullable();
            $table->string('payment_method_reference')->nullable();
            $table->unsignedBigInteger('captured_amount_minor')->nullable();
            $table->unsignedBigInteger('refunded_amount_minor')->default(0);
            $table->text('failure_message')->nullable();
            $table->index(['payable_type', 'payable_id']);
        });

        Schema::table('payment_core_webhook_inbox', function (Blueprint $table): void {
            $table->string('status', 16)->default('received');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_core_webhook_inbox', function (Blueprint $table): void {
            $table->dropColumn(['status', 'attempts', 'error']);
        });

        Schema::table('payment_core_intents', function (Blueprint $table): void {
            $table->dropIndex(['payable_type', 'payable_id']);
            $table->dropIndex(['provider_checkout_id']);
            $table->dropColumn([
                'payable_type', 'payable_id', 'provider_checkout_id', 'customer_reference',
                'payment_method_reference', 'captured_amount_minor', 'refunded_amount_minor', 'failure_message',
            ]);
        });
    }
};
