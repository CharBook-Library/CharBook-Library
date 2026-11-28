<?php

use App\Models\OfflineDevice;
use App\Models\OfflineLicense;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('device_hash', 64);
            $table->string('name', 80);
            $table->string('platform', 16);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'device_hash']);
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('offline_licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('offline_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->char('mark_code', 12)->unique();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 40)->nullable();
            $table->timestamps();
            $table->unique(['offline_device_id', 'book_id']);
            $table->index(['user_id', 'revoked_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach ([
                'offline_devices' => OfflineDevice::CHECK_CONSTRAINTS,
                'offline_licenses' => OfflineLicense::CHECK_CONSTRAINTS,
            ] as $table => $constraints) {
                foreach ($constraints as $name => $expression) {
                    DB::statement("alter table \"{$table}\" add constraint \"{$name}\" check ({$expression})");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_licenses');
        Schema::dropIfExists('offline_devices');
    }
};
