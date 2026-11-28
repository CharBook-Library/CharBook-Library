<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->unsignedInteger('work_coin_price')->default(0);
        });

        Schema::create('book_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('price_coins');
            $table->unsignedInteger('coins_premium_spent')->default(0);
            $table->unsignedInteger('coins_reward_spent')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'book_id']);
            $table->index(['book_id', 'created_at']);
        });

        Schema::table('creator_wallets', function (Blueprint $table) {
            $table->unsignedBigInteger('earnings_carry_micro')->default(0);
            $table->boolean('auto_payouts')->default(true);
        });

        Schema::table('payouts', function (Blueprint $table) {
            $table->string('currency', 3)->default('usd');
            $table->decimal('exchange_rate', 14, 6)->nullable();
            $table->decimal('amount_local', 12, 2)->nullable();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedBigInteger('ledger_debit_id')->nullable();
            $table->string('trigger', 10)->default('manual');
        });
    }

    public function down(): void
    {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropColumn(['currency', 'exchange_rate', 'amount_local', 'attempt', 'ledger_debit_id', 'trigger']);
        });

        Schema::table('creator_wallets', function (Blueprint $table) {
            $table->dropColumn(['earnings_carry_micro', 'auto_payouts']);
        });

        Schema::dropIfExists('book_purchases');

        Schema::table('books', function (Blueprint $table) {
            $table->dropColumn('work_coin_price');
        });
    }
};
