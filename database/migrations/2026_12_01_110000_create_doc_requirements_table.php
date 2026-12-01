<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doc_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('company');
            $table->string('business_type')->nullable();
            $table->string('code')->nullable();
            $table->string('package')->nullable();
            $table->string('request_name');
            $table->string('position')->nullable();
            $table->date('request_date')->nullable();
            $table->string('salesperson')->nullable();
            $table->string('usage')->default('daily');
            $table->string('important')->nullable();

            $table->text('requirement_summary')->nullable();
            $table->text('impact_of_requirement')->nullable();
            $table->text('purpose')->nullable();
            $table->text('proposed_solution')->nullable();

            $table->string('prepared_by_name')->nullable();
            $table->string('prepared_by_date')->nullable();
            $table->string('confirmed_by_name')->nullable();
            $table->string('confirmed_by_date')->nullable();
            $table->string('checked_by_name')->nullable();
            $table->string('checked_by_date')->nullable();
            $table->string('approved_by_name')->nullable();
            $table->string('approved_by_date')->nullable();

            $table->string('status')->default('draft');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doc_requirements');
    }
};
