<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chapter_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('period', 7);
            $table->string('content_key', 40);
            $table->unsignedInteger('weight_coins');
            $table->string('plan', 20);
            $table->timestamps();

            $table->unique(['user_id', 'period', 'content_key']);
            $table->index(['period', 'creator_id']);
        });

        Schema::create('creator_identity_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('document_type', 20);
            $table->string('front_path')->nullable();
            $table->string('back_path')->nullable();
            $table->string('selfie_path')->nullable();
            $table->string('legal_name', 160)->nullable();
            $table->string('document_last4', 4)->nullable();
            $table->date('document_expires_on')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 300)->nullable();
            $table->timestamp('files_purged_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('creator_wallets', function (Blueprint $table) {
            $table->timestamp('identity_verified_at')->nullable();
            $table->string('identity_stripe_account_id', 64)->nullable();
        });

        Schema::create('creator_fund_shares', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7);
            $table->foreignId('subscriber_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('micro_usd');
            $table->unsignedBigInteger('clawed_micro_usd')->default(0);
            $table->timestamps();

            $table->unique(['month', 'subscriber_id', 'creator_id']);
            $table->index(['subscriber_id', 'month']);
        });

        Schema::create('creator_fund_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('revenue_event_id')->unique()->constrained('revenue_events')->cascadeOnDelete();
            $table->string('month', 7);
            $table->foreignId('subscriber_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('reduction_micro_usd');
            $table->unsignedBigInteger('netted_micro_usd')->default(0);
            $table->unsignedBigInteger('clawed_micro_usd')->default(0);
            $table->unsignedBigInteger('unmatched_micro_usd')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_fund_reversals');
        Schema::dropIfExists('creator_fund_shares');
        Schema::table('creator_wallets', function (Blueprint $table) {
            $table->dropColumn(['identity_verified_at', 'identity_stripe_account_id']);
        });
        Schema::dropIfExists('creator_identity_verifications');
        Schema::dropIfExists('subscription_reads');
    }
};
