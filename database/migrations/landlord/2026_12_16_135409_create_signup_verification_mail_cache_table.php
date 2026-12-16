<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'landlord';

    public function up(): void
    {
        Schema::connection('landlord')->create('signup_verification_mail_cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration')->index();
        });
    }

    public function down(): void
    {
        if (DB::connection('landlord')->table('signup_verification_mail_cache')->where('expiration', '>', now()->timestamp)->exists()) {
            throw new RuntimeException('Active verification email reservations must expire before rollback.');
        }
        Schema::connection('landlord')->dropIfExists('signup_verification_mail_cache');
    }
};
