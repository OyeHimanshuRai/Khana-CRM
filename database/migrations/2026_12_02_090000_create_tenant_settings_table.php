<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| One restaurant's own settings, beside the platform's.
|
| `settings` is one table for the whole platform (the platform's own brand, SMTP, Firebase ...). This is the
| overlay a company can have of its own - first of all its own Razorpay account - without touching that table:
| purely additive, nothing existing is altered, and a company with no rows here behaves exactly as before.
|
| Secret values (the Razorpay secret, the webhook secret) are stored encrypted by the application; see
| App\Models\TenantSetting.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 100);
            $table->text('value')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
