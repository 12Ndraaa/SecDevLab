<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('learning_track', 50)->nullable();
            $table->json('onboarding_answers')->nullable();
            $table->timestamp('onboarding_completed_at')->nullable();
        });

        // Existing users are not sent to the questionnaire, the dashboard only offers it.
        DB::table('users')->update(['onboarding_completed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['learning_track', 'onboarding_answers', 'onboarding_completed_at']);
        });
    }
};
