<?php

/*
 * Creates the table that drives the whole flow.
 *
 * Every other file reads or changes a row here. If a worker dies halfway, this
 * row is how the system knows where it stopped.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_domains', function (Blueprint $table) {
            $table->id();

            // 253 characters is the longest valid hostname. The unique index is
            // the final word when two tenants submit the same domain at once.
            $table->string('domain', 253)->unique();

            // Use foreignUuid() if your tenants have UUID keys. Deletion is
            // restricted on purpose: a tenant's domains must be deprovisioned
            // first, or their virtual hosts and certificates would be orphaned.
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();

            // A plain string, not a database enum. An enum that is missing a
            // value tends to be discovered while trying to save a failure.
            $table->string('status', 20)->index();

            $table->string('verification_token', 64);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('certificate_expires_at')->nullable()->index();

            // Shown to the tenant, so it never contains raw command output.
            $table->text('last_error')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_domains');
    }
};
