<?php

use App\Models\ManualEntitlement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('plan', 20);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('reason', 500);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at', 'ends_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (ManualEntitlement::CHECK_CONSTRAINTS as $name => $expression) {
                DB::statement("alter table \"manual_entitlements\" add constraint \"{$name}\" check ({$expression})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_entitlements');
    }
};
