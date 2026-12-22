<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * InvoiceKit tables. Every amount is an integer number of minor units (cents)
 * in the document's currency; every rate is an integer number of basis points
 * (10000 = 100%). No floating point value is ever stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One billing identity per workspace. Values are copied into drafts and frozen on issue.
        Schema::create('billing_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name', 160);
            $table->text('address')->nullable();
            $table->string('email', 254)->nullable();
            $table->string('tax_id', 64)->nullable();
            // Content-addressed private file (workspaces/{id}/logos/{sha256}.{ext}): never overwritten.
            $table->string('logo_path', 255)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->string('invoice_prefix', 12)->default('INV-');
            $table->string('estimate_prefix', 12)->default('EST-');
            $table->unsignedSmallInteger('payment_days')->default(30);
            $table->unsignedSmallInteger('estimate_days')->default(30);
            $table->text('default_terms')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('email', 254)->nullable();
            $table->text('address')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'archived_at']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->unsignedBigInteger('unit_minor');
            $table->unsignedInteger('tax_bps')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'archived_at']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // estimate, invoice
            // Customers and documents are archived, never deleted; cascades only serve workspace deletion.
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            // An accepted estimate converts into at most one invoice.
            $table->foreignId('source_estimate_id')->nullable()->unique()->constrained('documents')->nullOnDelete();
            $table->string('number', 32)->nullable();
            $table->string('state', 12); // draft, sent, accepted, declined (estimates); draft, issued, void (invoices)
            $table->char('currency', 3);
            // Customer details copied into the draft; refreshed only on request while a draft.
            $table->json('customer_snapshot');
            // Business and customer details frozen when the document is sent or issued.
            $table->json('party_snapshot')->nullable();
            $table->date('issued_on')->nullable();
            $table->date('due_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->unsignedSmallInteger('payment_days')->default(30);
            $table->date('responded_on')->nullable();
            $table->string('response_note', 500)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->text('terms')->nullable();
            $table->text('internal_note')->nullable(); // never shown to customers
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // Numbers are permanent and never reused within a workspace's series.
            $table->unique(['workspace_id', 'kind', 'number']);
            $table->index(['workspace_id', 'kind', 'state']);
        });

        Schema::create('document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 500);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_minor');
            $table->unsignedInteger('discount_bps')->default(0);
            $table->unsignedInteger('tax_bps')->default(0);
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('total_minor');
            $table->timestamps();
            $table->unique(['document_id', 'position']);
        });

        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('series', 20); // estimate, invoice
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
            $table->unique(['workspace_id', 'series']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->date('paid_on');
            $table->string('reference', 120)->nullable();
            // The form's one-time key: a retried submission finds the payment it already made.
            $table->string('request_key', 64);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['document_id', 'request_key']);
        });

        Schema::create('document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique(); // sha256 of the token; the token itself is never stored
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_links');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('number_sequences');
        Schema::dropIfExists('document_lines');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('products');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('billing_profiles');
    }
};
