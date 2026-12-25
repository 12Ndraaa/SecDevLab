<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('cve_articles');
    }

    /** Restores the empty table only, so the older migrations can still roll back. */
    public function down(): void
    {
        Schema::create('cve_articles', function (Blueprint $table) {
            $table->id();
            $table->string('cve_id', 32)->unique();
            $table->string('slug', 191)->unique();
            $table->unsignedSmallInteger('cve_year')->index();
            $table->string('category_id', 100)->nullable();
            $table->string('lab_id', 64)->nullable();
            $table->string('title', 500);
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->string('severity', 20)->default('MEDIUM')->index();
            $table->string('affected_product', 500)->nullable();
            $table->text('summary')->nullable();
            $table->longText('technical_analysis')->nullable();
            $table->longText('poc_content')->nullable();
            $table->longText('mitigation')->nullable();
            $table->json('references_json')->nullable();
            $table->string('source_repo', 100)->default('manual');
            $table->boolean('is_hot')->default(false)->index();
            $table->string('status', 20)->default('published')->index();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->foreign('category_id')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('lab_id')->references('id')->on('labs')->nullOnDelete();
            $table->index(['category_id', 'status']);
            $table->index(['cve_year', 'severity']);
            $table->index(['status', 'is_hot', 'cve_year', 'cvss_score', 'id'], 'cve_articles_listing_idx');
            $table->index(['is_hot', 'cve_year', 'id'], 'cve_articles_owner_idx');
        });
    }
};
