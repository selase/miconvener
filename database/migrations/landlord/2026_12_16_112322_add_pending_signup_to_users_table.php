<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'landlord';

    public function up(): void
    {
        Schema::connection('landlord')->table('users', function (Blueprint $table): void {
            $table->text('pending_signup')->nullable();
        });
    }

    public function down(): void
    {
        if (App\Models\User::query()->whereNotNull('pending_signup')->exists()) {
            throw new RuntimeException('Complete or explicitly retire pending signups before rollback.');
        }
        Schema::connection('landlord')->table('users', function (Blueprint $table): void {
            $table->dropColumn('pending_signup');
        });
    }
};
