<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * InvoiceKit 0.2.0: multi-currency, credit notes and recurring invoices.
 * Amounts stay integer minor units in the document's own currency. Nothing
 * is ever converted between currencies.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Multi-currency. A customer may have its own billing currency (null = the workspace's default),
        // and each product is priced in one currency.
        Schema::table('customers', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('address');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->char('currency', 3)->default('USD')->after('unit_minor');
        });
        // Existing products were priced in their workspace's billing currency.
        foreach (DB::table('billing_profiles')->select(['workspace_id', 'currency'])->get() as $profile) {
            DB::table('products')->where('workspace_id', $profile->workspace_id)->update(['currency' => $profile->currency]);
        }

        // Credit notes have their own number series.
        Schema::table('billing_profiles', function (Blueprint $table) {
            $table->string('credit_note_prefix', 12)->default('CN-')->after('estimate_prefix');
        });

        // Recurring invoices: a schedule with a frozen set of lines that makes one invoice per period.
        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->char('currency', 3);
            $table->string('interval_unit', 5); // week, month, year
            $table->unsignedTinyInteger('interval_count')->default(1);
            // Occurrence n falls on anchor_on + n intervals (months never overflow: Jan 31 → Feb 28 → Mar 31).
            $table->date('anchor_on');
            $table->unsignedInteger('next_index')->default(0);
            $table->date('next_on')->nullable(); // null once the schedule has ended
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('max_count')->nullable();
            $table->unsignedInteger('generated_count')->default(0);
            $table->string('mode', 5)->default('draft'); // draft: leave a draft for review; issue: issue it at once
            $table->boolean('email_customer')->default(false);
            $table->unsignedSmallInteger('payment_days')->default(30);
            $table->text('terms')->nullable();
            $table->text('internal_note')->nullable();
            $table->json('lines');
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason', 200)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'next_on']);
            $table->index('next_on');
        });

        Schema::table('documents', function (Blueprint $table) {
            // Room for the credit_note kind.
            $table->string('kind', 20)->change();
            // A credit note points at the invoice it reduces.
            $table->foreignId('credited_invoice_id')->nullable()->after('source_estimate_id')->constrained('documents')->cascadeOnDelete();
            // An invoice made by a schedule records which period it covers; one invoice per period.
            $table->foreignId('recurring_invoice_id')->nullable()->after('credited_invoice_id')->constrained('recurring_invoices')->nullOnDelete();
            $table->date('period_on')->nullable()->after('recurring_invoice_id');
            $table->date('period_ends_on')->nullable()->after('period_on');
            $table->unique(['recurring_invoice_id', 'period_on']);
        });
    }

    public function down(): void
    {
        // Foreign keys first: MySQL and MariaDB keep the unique index while a key uses it.
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['recurring_invoice_id']);
            $table->dropForeign(['credited_invoice_id']);
        });
        // Rolling back removes credit notes; 0.1.0 has no such documents.
        DB::table('documents')->where('kind', 'credit_note')->delete();
        Schema::table('documents', function (Blueprint $table) {
            $table->dropUnique(['recurring_invoice_id', 'period_on']);
            $table->string('kind', 10)->change();
            $table->dropColumn(['credited_invoice_id', 'recurring_invoice_id', 'period_on', 'period_ends_on']);
        });
        Schema::dropIfExists('recurring_invoices');
        Schema::table('billing_profiles', fn (Blueprint $table) => $table->dropColumn('credit_note_prefix'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('currency'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('currency'));
    }
};
