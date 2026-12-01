<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mã đặt lại mật khẩu lưu dạng băm và đếm số lần nhập sai.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Mã cũ đang lưu dạng thô, không so được với bản băm. Xóa đi, người dùng yêu cầu mã mới.
        DB::table('password_reset_tokens')->delete();

        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->string('token', 255)->change();
            $table->unsignedTinyInteger('attempts')->default(0)->after('token');
        });
    }

    public function down(): void
    {
        // Mã dạng băm không vừa cột cũ. Mã chỉ sống 15 phút nên xóa đi, người dùng yêu cầu mã mới.
        DB::table('password_reset_tokens')->delete();

        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropColumn('attempts');
            $table->string('token', 10)->change();
        });
    }
};
