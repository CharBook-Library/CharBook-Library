<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creator_identity_verifications', function (Blueprint $table) {
            $table->string('provider', 20)->nullable();
            $table->string('provider_reference', 64)->nullable()->unique();
            $table->string('provider_session_id', 120)->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->text('session_url')->nullable();
            $table->timestamp('session_expires_at')->nullable();
            $table->string('stripe_account_id', 64)->nullable();
            $table->string('document_country', 3)->nullable();
            $table->boolean('over_18')->nullable();
            $table->string('document_fingerprint', 64)->nullable();
            $table->string('birth_fingerprint', 64)->nullable();
            $table->timestamp('checked_at')->nullable();

            $table->unique(['provider', 'provider_session_id']);
            $table->index('document_fingerprint');
            $table->index(['provider', 'status', 'created_at']);
        });

        DB::table('creator_identity_verifications')
            ->where('status', 'pending')
            ->whereNull('provider')
            ->update([
                'status' => 'expired',
                'provider_status' => 'legacy_manual',
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        $withFiles = fn () => DB::table('creator_identity_verifications')
            ->where(fn ($query) => $query->whereNotNull('front_path')->orWhereNotNull('back_path')->orWhereNotNull('selfie_path'));

        if ($withFiles()->exists()) {
            $disk = Storage::build(['driver' => 'local', 'root' => storage_path('app/identity')]);
            $withFiles()
                ->select(['id', 'front_path', 'back_path', 'selfie_path'])
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($disk) {
                    foreach ($rows as $row) {
                        foreach ([$row->front_path, $row->back_path, $row->selfie_path] as $path) {
                            if (is_string($path) && $path !== '' && ! str_contains($path, '..')) {
                                try {
                                    $disk->delete($path);
                                } catch (\Throwable $e) {
                                    report($e);
                                }
                            }
                        }
                    }
                });
        }

        Schema::table('creator_identity_verifications', function (Blueprint $table) {
            $table->dropColumn(['front_path', 'back_path', 'selfie_path', 'files_purged_at']);
        });
    }

    public function down(): void
    {
        Schema::table('creator_identity_verifications', function (Blueprint $table) {
            $table->string('front_path')->nullable();
            $table->string('back_path')->nullable();
            $table->string('selfie_path')->nullable();
            $table->timestamp('files_purged_at')->nullable();
        });

        Schema::table('creator_identity_verifications', function (Blueprint $table) {
            $table->dropUnique(['provider', 'provider_session_id']);
            $table->dropUnique(['provider_reference']);
            $table->dropIndex(['document_fingerprint']);
            $table->dropIndex(['provider', 'status', 'created_at']);
        });

        Schema::table('creator_identity_verifications', function (Blueprint $table) {
            $table->dropColumn([
                'provider',
                'provider_reference',
                'provider_session_id',
                'provider_status',
                'session_url',
                'session_expires_at',
                'stripe_account_id',
                'document_country',
                'over_18',
                'document_fingerprint',
                'birth_fingerprint',
                'checked_at',
            ]);
        });
    }
};
