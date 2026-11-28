<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('version', 32);
            $table->string('title', 160);
            $table->text('summary')->nullable();
            $table->longText('content');
            $table->char('content_sha256', 64);
            $table->boolean('requires_acceptance')->default(false);
            $table->timestampTz('published_at', 6);
            $table->timestamps();

            $table->unique(['type', 'version']);
            $table->index(['type', 'published_at']);
        });

        Schema::create('consent_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('subject_ref', 64)->nullable();
            $table->string('kind', 32);
            $table->string('action', 24);
            $table->unsignedBigInteger('legal_document_id')->nullable();
            $table->string('document_version', 32)->nullable();
            $table->char('document_sha256', 64)->nullable();
            $table->json('choices')->nullable();
            $table->string('method', 40);
            $table->string('source', 60);
            $table->timestampTz('occurred_at', 6);
            $table->char('evidence_sha256', 64);
            $table->char('prev_hash', 64);
            $table->char('record_hash', 64)->unique();

            $table->index(['user_id', 'kind', 'id']);
            $table->index(['subject_ref', 'kind', 'id']);
            $table->index(['kind', 'occurred_at']);
            $table->index(['document_version']);
            $table->index('occurred_at');
        });

        Schema::create('consent_evidence', function (Blueprint $table) {
            $table->unsignedBigInteger('consent_record_id')->primary();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->char('email_hmac', 64)->nullable();
            $table->timestampTz('created_at', 6);

            $table->foreign('consent_record_id')->references('id')->on('consent_records')->cascadeOnDelete();
            $table->index('email_hmac');
        });

        Schema::create('consent_chain_heads', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_record_id')->nullable();
            $table->char('last_hash', 64);
            $table->unsignedBigInteger('records_count')->default(0);
            $table->timestamps();
        });

        DB::table('consent_chain_heads')->insert([
            'id' => 1,
            'last_record_id' => null,
            'last_hash' => str_repeat('0', 64),
            'records_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createImmutabilityTriggers();
    }

    public function down(): void
    {
        $this->dropImmutabilityTriggers();

        Schema::dropIfExists('consent_evidence');
        Schema::dropIfExists('consent_chain_heads');
        Schema::dropIfExists('consent_records');
        Schema::dropIfExists('legal_documents');
    }

    private function createImmutabilityTriggers(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION charbook_block_mutation() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'La tabla % es de solo inserción: no se puede % un registro.', TG_TABLE_NAME, lower(TG_OP);
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER consent_records_append_only BEFORE UPDATE OR DELETE ON consent_records FOR EACH ROW EXECUTE FUNCTION charbook_block_mutation();');
            DB::unprepared('CREATE TRIGGER legal_documents_append_only BEFORE UPDATE OR DELETE ON legal_documents FOR EACH ROW EXECUTE FUNCTION charbook_block_mutation();');
            DB::unprepared('CREATE TRIGGER consent_evidence_no_update BEFORE UPDATE ON consent_evidence FOR EACH ROW EXECUTE FUNCTION charbook_block_mutation();');

            return;
        }

        if ($driver === 'sqlite') {
            foreach (['consent_records', 'legal_documents'] as $table) {
                foreach (['UPDATE', 'DELETE'] as $operation) {
                    $name = $table.'_block_'.strtolower($operation);
                    DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON {$table} BEGIN SELECT RAISE(ABORT, 'La tabla {$table} es de solo inserción.'); END;");
                }
            }
            DB::unprepared("CREATE TRIGGER consent_evidence_block_update BEFORE UPDATE ON consent_evidence BEGIN SELECT RAISE(ABORT, 'La evidencia no se puede modificar.'); END;");
        }
    }

    private function dropImmutabilityTriggers(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS consent_records_append_only ON consent_records;');
            DB::unprepared('DROP TRIGGER IF EXISTS legal_documents_append_only ON legal_documents;');
            DB::unprepared('DROP TRIGGER IF EXISTS consent_evidence_no_update ON consent_evidence;');
            DB::unprepared('DROP FUNCTION IF EXISTS charbook_block_mutation();');

            return;
        }

        if ($driver === 'sqlite') {
            foreach (['consent_records', 'legal_documents'] as $table) {
                foreach (['update', 'delete'] as $operation) {
                    DB::unprepared("DROP TRIGGER IF EXISTS {$table}_block_{$operation};");
                }
            }
            DB::unprepared('DROP TRIGGER IF EXISTS consent_evidence_block_update;');
        }
    }
};
