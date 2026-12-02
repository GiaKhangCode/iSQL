<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Dữ liệu tối thiểu cho môi trường thật: vai trò, chủ đề và MỘT tài khoản quản trị lấy từ ADMIN_EMAIL /
 * ADMIN_PASSWORD. Không tạo tài khoản demo. Chạy lại được ở mỗi lần triển khai: đã có người quản lý phân quyền thì
 * không tạo hay sửa tài khoản nào.
 */
class ProductionSeeder extends Seeder
{
    private const MIN_PASSWORD_LENGTH = 12;

    public function run(): void
    {
        $this->call([AccessRoleSeeder::class, TopicSeeder::class]);

        if (app(AccessControlService::class)->hasActiveHolder('access.manage')) {
            return;
        }

        $email = strtolower(trim((string) config('isql.admin_email')));
        $password = (string) config('isql.admin_password');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException(
                'Chưa có tài khoản quản trị. Đặt ADMIN_EMAIL và ADMIN_PASSWORD (ít nhất ' . self::MIN_PASSWORD_LENGTH . ' ký tự).'
            );
        }
        if (User::where('email', $email)->exists()) {
            throw new RuntimeException("Tài khoản {$email} đã tồn tại nhưng không quản lý được phân quyền; chọn email khác.");
        }

        User::create([
            'email'           => $email,
            'name'            => 'Quản trị viên',
            'initials'        => 'AD',
            'hashed_password' => Hash::make($password),
            'account_type'    => 'staff',
            'initial_role'    => 'admin',
            'status'          => 'Active',
        ]);
    }
}
