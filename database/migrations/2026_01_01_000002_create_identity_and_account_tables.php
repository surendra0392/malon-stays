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
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone', 32)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('account_closed_at')->nullable();
            $table->unsignedBigInteger('referred_by_user_id')->nullable();
            $table->string('password');
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('email', 'users_email_unique');
            $table->unique('phone', 'users_phone_unique');

            $table->foreign('referred_by_user_id', 'users_referred_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email');
            $table->string('token');
            $table->timestamp('created_at')->nullable();

            $table->primary('email');
        });

        Schema::create('admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role', 40);
            $table->boolean('is_active')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('email', 'admins_email_unique');
            $table->index('is_active', 'admins_is_active_index');
            $table->index('role', 'admins_role_index');
        });

        Schema::create('admin_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email');
            $table->string('token');
            $table->timestamp('created_at')->nullable();

            $table->primary('email');
        });

        Schema::create('owners', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 32)->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('account_closed_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('status', 32)->default('pending_verification');
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('email', 'owners_email_unique');
            $table->unique('phone', 'owners_phone_unique');
            $table->index('status', 'owners_status_index');

            $table->foreign('approved_by_admin_id', 'owners_approved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('owner_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email');
            $table->string('token');
            $table->timestamp('created_at')->nullable();

            $table->primary('email');
        });

        Schema::create('account_deletion_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('request_reference', 64);
            $table->string('account_type', 16);
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('requester_email')->nullable();
            $table->string('source', 32);
            $table->string('status', 32)->default('pending_verification');
            $table->json('blocking_reasons')->nullable();
            $table->string('verification_token_hash', 128)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('account_id', 'account_deletion_requests_account_id_idx');
            $table->unique('request_reference', 'account_deletion_requests_request_reference_unique');
            $table->index(['status', 'verification_expires_at'], 'account_deletion_requests_status_expires_idx');
            $table->index('verification_token_hash', 'account_deletion_requests_token_idx');
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('identity_and_accounts', ['users', 'password_reset_tokens', 'admins', 'admin_password_reset_tokens', 'owners', 'owner_password_reset_tokens', 'account_deletion_requests']);

        Schema::dropIfExists('account_deletion_requests');
        Schema::dropIfExists('owner_password_reset_tokens');
        Schema::dropIfExists('owners');
        Schema::dropIfExists('admin_password_reset_tokens');
        Schema::dropIfExists('admins');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
