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
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('tokenable_type');
            $table->unsignedBigInteger('tokenable_id');
            $table->text('name');
            $table->string('token', 64);
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('expires_at', 'personal_access_tokens_expires_at_index');
            $table->unique('token', 'personal_access_tokens_token_unique');
            $table->index(['tokenable_type', 'tokenable_id'], 'personal_access_tokens_tokenable_type_tokenable_id_index');
        });

        Schema::create('passkeys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->string('credential_id');
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('credential_id', 'passkeys_credential_id_unique');
            $table->index('user_id', 'passkeys_user_id_index');

            $table->foreign('user_id', 'passkeys_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('otp_challenges', function (Blueprint $table): void {
            $table->id();
            $table->string('purpose', 40);
            $table->string('role', 20);
            $table->string('phone', 15);
            $table->string('code_hash');
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->string('ip_address', 45)->nullable();
            $table->string('device_id', 100)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('provider_accepted_at')->nullable();
            $table->string('provider_reference', 100)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->char('reference', 36)->nullable();
            $table->string('provider', 20)->nullable();
            $table->string('provider_service', 34)->nullable();
            $table->timestamp('provider_reserved_until')->nullable();
            $table->string('registration_grant_hash', 64)->nullable();
            $table->timestamp('registration_grant_expires_at')->nullable();

            $table->index('created_at', 'otp_challenges_created_at_index');
            $table->index('expires_at', 'otp_challenges_expires_at_index');
            $table->index(['owner_id', 'purpose'], 'otp_challenges_owner_id_purpose_index');
            $table->index(['phone', 'created_at'], 'otp_challenges_phone_created_at_index');
            $table->index(['phone', 'purpose', 'status'], 'otp_challenges_phone_purpose_status_index');
            $table->unique('reference', 'otp_challenges_reference_unique');
            $table->unique('registration_grant_hash', 'otp_challenges_registration_grant_hash_unique');
            $table->index(['user_id', 'purpose'], 'otp_challenges_user_id_purpose_index');

            $table->foreign('owner_id', 'otp_challenges_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
            $table->foreign('user_id', 'otp_challenges_user_id_foreign')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('authentication_security', ['personal_access_tokens', 'passkeys', 'otp_challenges']);

        Schema::dropIfExists('otp_challenges');
        Schema::dropIfExists('passkeys');
        Schema::dropIfExists('personal_access_tokens');
    }
};
