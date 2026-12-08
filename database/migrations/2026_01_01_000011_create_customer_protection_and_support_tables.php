<?php

declare(strict_types=1);

use App\Support\DatabaseRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_protection_cases', function (Blueprint $table): void {
            $table->id();
            $table->string('case_reference', 48);
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('owner_id');
            $table->string('category', 64);
            $table->string('status', 32)->default('open');
            $table->string('fault_attribution', 32)->default('unassessed');
            $table->unsignedBigInteger('fault_verified_by_admin_id')->nullable();
            $table->timestamp('fault_verified_at')->nullable();
            $table->string('priority', 32)->default('standard');
            $table->text('description');
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution_type', 64)->nullable();
            $table->text('resolution_summary')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['owner_id', 'status'], 'cpc_owner_status_idx');
            $table->index(['property_id', 'status', 'fault_attribution'], 'cpc_prop_status_attr_idx');
            $table->unique('case_reference', 'customer_protection_cases_case_reference_unique');
            $table->index(['owner_id', 'status'], 'customer_protection_cases_owner_id_status_index');
            $table->index('reservation_id', 'customer_protection_cases_reservation_id_index');
            $table->index(['status', 'priority', 'sla_due_at'], 'customer_protection_cases_status_priority_sla_due_at_index');
            $table->index(['user_id', 'status'], 'customer_protection_cases_user_id_status_index');

            $table->foreign('assigned_admin_id', 'customer_protection_cases_assigned_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('fault_verified_by_admin_id', 'customer_protection_cases_fault_verified_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_id', 'customer_protection_cases_owner_id_foreign')->references('id')->on('owners')->restrictOnDelete();
            $table->foreign('property_id', 'customer_protection_cases_property_id_foreign')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('reservation_id', 'customer_protection_cases_reservation_id_foreign')->references('id')->on('reservations')->restrictOnDelete();
            $table->foreign('user_id', 'customer_protection_cases_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('customer_protection_case_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_protection_case_id');
            $table->string('sender_type', 32);
            $table->unsignedBigInteger('sender_id');
            $table->string('sender_name');
            $table->text('message');
            $table->string('attachment_path', 500)->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime', 128)->nullable();
            $table->boolean('is_internal_note')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['customer_protection_case_id', 'created_at'], 'cpc_msg_case_created_idx');

            $table->foreign('customer_protection_case_id', 'cpc_messages_case_id_fk')->references('id')->on('customer_protection_cases')->cascadeOnDelete();
        });

        Schema::create('platform_relocation_subsidies', function (Blueprint $table): void {
            $table->id();
            $table->string('subsidy_reference', 64);
            $table->unsignedBigInteger('source_reservation_id');
            $table->unsignedBigInteger('replacement_reservation_id');
            $table->unsignedBigInteger('customer_protection_case_id')->nullable();
            $table->unsignedBigInteger('source_amount_minor');
            $table->unsignedBigInteger('destination_amount_minor');
            $table->unsignedBigInteger('subsidy_amount_minor');
            $table->string('currency', 3)->default('INR');
            $table->string('status', 32)->default('calculated');
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('funding_reference', 128)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('subsidy_reference', 'platform_relocation_subsidies_subsidy_reference_unique');
            $table->index(['status', 'created_at'], 'prs_status_created_idx');
            $table->unique(['source_reservation_id', 'replacement_reservation_id'], 'subsidy_pair_unique');

            $table->foreign('approved_by_admin_id', 'platform_relocation_subsidies_approved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('customer_protection_case_id', 'prs_case_fk')->references('id')->on('customer_protection_cases')->nullOnDelete();
            $table->foreign('replacement_reservation_id', 'prs_rep_res_fk')->references('id')->on('reservations')->cascadeOnDelete();
            $table->foreign('source_reservation_id', 'prs_src_res_fk')->references('id')->on('reservations')->cascadeOnDelete();
        });

        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            $table->string('ticket_reference', 48);
            $table->string('ticket_type', 32);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('property_id')->nullable();
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('subject');
            $table->string('category', 64);
            $table->string('status', 32)->default('open');
            $table->string('priority', 32)->default('standard');
            $table->text('message');
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->timestamp('sla_due_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_reply_at')->nullable();
            $table->string('last_reply_by_type', 32)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['ticket_type', 'owner_id', 'status'], 'sup_type_owner_status_idx');
            $table->index(['ticket_type', 'status', 'created_at'], 'sup_type_status_created_idx');
            $table->index(['ticket_type', 'user_id', 'status'], 'sup_type_user_status_idx');
            $table->index('category', 'support_tickets_category_index');
            $table->index('priority', 'support_tickets_priority_index');
            $table->index('sla_due_at', 'support_tickets_sla_due_at_index');
            $table->index('status', 'support_tickets_status_index');
            $table->unique('ticket_reference', 'support_tickets_ticket_reference_unique');
            $table->index('ticket_type', 'support_tickets_ticket_type_index');

            $table->foreign('assigned_admin_id', 'support_tickets_assigned_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_id', 'support_tickets_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
            $table->foreign('property_id', 'support_tickets_property_id_foreign')->references('id')->on('properties')->nullOnDelete();
            $table->foreign('reservation_id', 'support_tickets_reservation_id_foreign')->references('id')->on('reservations')->nullOnDelete();
            $table->foreign('user_id', 'support_tickets_user_id_foreign')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('support_ticket_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('support_ticket_id');
            $table->string('sender_type', 32);
            $table->unsignedBigInteger('sender_id');
            $table->string('sender_name');
            $table->text('message');
            $table->string('attachment_path', 500)->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime', 128)->nullable();
            $table->boolean('is_internal_note')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['support_ticket_id', 'created_at'], 'sup_msg_ticket_created_idx');

            $table->foreign('support_ticket_id', 'support_ticket_messages_support_ticket_id_foreign')->references('id')->on('support_tickets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('customer_protection_and_support', ['customer_protection_cases', 'customer_protection_case_messages', 'platform_relocation_subsidies', 'support_tickets', 'support_ticket_messages']);

        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('platform_relocation_subsidies');
        Schema::dropIfExists('customer_protection_case_messages');
        Schema::dropIfExists('customer_protection_cases');
    }
};
