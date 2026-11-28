<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('stripe_last_event_created')->nullable();
            $table->unsignedSmallInteger('stripe_last_event_priority')->nullable();
            $table->string('stripe_last_event_id', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn([
                'stripe_last_event_created',
                'stripe_last_event_priority',
                'stripe_last_event_id',
            ]);
        });
    }
};
