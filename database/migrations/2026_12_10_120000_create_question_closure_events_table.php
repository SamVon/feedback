<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_closure_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('survey_id');
            $table->uuid('survey_version_id');
            $table->string('question_code', 60);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['survey_id', 'question_code']);
            $table->index(['survey_version_id', 'question_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_closure_events');
    }
};
