<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['paymongo_webhook_inbox', 'paymongo_flows'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('dispatch_token')->nullable();
                $table->timestamp('dispatch_expires_at')->nullable();
                $table->unsignedInteger('dispatch_failures')->default(0);
                $table->timestamp('last_dispatch_failure_at')->nullable();
            });
        }
        Schema::table('paymongo_flows', function (Blueprint $table): void {
            $table->timestamp('provider_retry_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['paymongo_webhook_inbox', 'paymongo_flows'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['dispatch_token', 'dispatch_expires_at', 'dispatch_failures', 'last_dispatch_failure_at']);
            });
        }
        Schema::table('paymongo_flows', function (Blueprint $table): void {
            $table->dropColumn('provider_retry_at');
        });
    }
};
