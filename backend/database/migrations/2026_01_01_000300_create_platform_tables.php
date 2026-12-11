<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-cutting platform tables: audit trail, file attachments, document numbering
 * sequences and API idempotency keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('event', 60);
            $table->string('module', 50);
            $table->string('auditable_type', 100)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('device_identifier', 100)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'created_at']);
            $table->index(['module', 'event', 'created_at']);
            $table->index('created_at');
        });
        DatabaseGuards::createTrigger('trg_audit_logs_no_update', 'BEFORE', 'UPDATE', 'audit_logs', DatabaseGuards::appendOnlyBody('audit_logs'));
        DatabaseGuards::createTrigger('trg_audit_logs_no_delete', 'BEFORE', 'DELETE', 'audit_logs', DatabaseGuards::appendOnlyBody('audit_logs'));

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('attachable_type', 100);
            $table->unsignedBigInteger('attachable_id');
            $table->string('category', 50)->default('general');
            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['attachable_type', 'attachable_id']);
        });

        /*
         * scope_key encodes (calendar year, optional branch) as a NOT NULL string because MySQL unique
         * indexes treat NULLs as distinct, which would allow duplicate sequences.
         */
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 50);
            $table->string('scope_key', 60);
            $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('prefix', 30);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->unsignedTinyInteger('padding')->default(6);
            $table->timestamps();

            $table->unique(['document_type', 'scope_key']);
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 100);
            $table->string('request_method', 10);
            $table->string('request_path', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('attachments');
        DatabaseGuards::dropTrigger('trg_audit_logs_no_delete');
        DatabaseGuards::dropTrigger('trg_audit_logs_no_update');
        Schema::dropIfExists('audit_logs');
    }
};
