<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mỗi email chỉ giữ một mã đặt lại mật khẩu.
 *
 * Trước đây cột email chỉ có index thường: hai yêu cầu gửi mã cùng lúc chạy "xóa rồi chèn" chặn lẫn nhau
 * (deadlock, trả 500). Có khóa duy nhất thì việc ghi mã là một câu upsert.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Email nào đang có nhiều mã thì không biết mã nào là mã người dùng nhận sau cùng. Mã chỉ sống 15 phút
        // nên xóa đi, người dùng yêu cầu mã mới.
        $duplicated = DB::table('password_reset_tokens')
            ->select('email')
            ->groupBy('email')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('email');
        if ($duplicated->isNotEmpty()) {
            DB::table('password_reset_tokens')->whereIn('email', $duplicated)->delete();
        }

        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropIndex(['email']);
            $table->unique('email');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->index('email');
        });
    }
};
