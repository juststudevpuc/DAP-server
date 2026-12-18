<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_chunks', function (Blueprint $table) {
            $table->id();
            $table->string('policy_id', 120);
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->text('content');
            $table->json('keywords')->nullable();
            $table->string('version')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'policy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_chunks');
    }
};
