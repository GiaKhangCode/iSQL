<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trạng thái chấm của lượt đã nộp khi chấm qua hàng đợi. Dòng cũ để trống (đã chấm ngay lúc nộp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_attempts', function (Blueprint $table) {
            $table->string('grading_status', 20)->nullable()->index();
            $table->text('grading_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activity_attempts', function (Blueprint $table) {
            $table->dropIndex(['grading_status']);
            $table->dropColumn(['grading_status', 'grading_error']);
        });
    }
};
