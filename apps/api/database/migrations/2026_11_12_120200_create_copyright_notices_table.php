<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('copyright_notices', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 24)->unique();
            $table->string('status', 24)->default('received');
            $table->string('content_url', 500);
            $table->unsignedBigInteger('book_id')->nullable();
            $table->unsignedBigInteger('content_owner_id')->nullable();
            $table->text('work_description');
            $table->text('facts');
            $table->string('filer_name', 160);
            $table->string('filer_capacity', 20);
            $table->string('represented_name', 160)->nullable();
            $table->string('email', 160);
            $table->string('alt_email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 300);
            $table->boolean('sworn_statement');
            $table->boolean('penalty_acknowledged');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('counter_notice')->nullable();
            $table->timestamp('counter_received_at')->nullable();
            $table->timestamp('content_removed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('admin_notes')->nullable();
            $table->unsignedBigInteger('handled_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('content_owner_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('copyright_notices');
    }
};
