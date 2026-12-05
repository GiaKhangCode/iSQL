<?php

namespace App\Services;

use App\Models\User;
use App\Mail\ResetPasswordOtpMail;
use App\Services\Access\AccessControlService;
use App\Services\Concerns\PaginatesByTime;
use App\Models\AccessRole;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class UserService
{
    use PaginatesByTime;

    private const OTP_MINUTES = 15;
    private const OTP_MAX_ATTEMPTS = 5;
    private const OTP_WRONG = 'Mã xác thực không chính xác.';
    private const OTP_EXHAUSTED = 'Bạn đã nhập sai quá nhiều lần. Vui lòng yêu cầu mã mới.';

    public function __construct(private readonly AccessControlService $access)
    {
    }

    /** Không được để hệ thống không còn tài khoản Active nào giữ quyền access.manage. */
    private function assertNotLastAccessManager(User $user, string $field, string $message): void
    {
        if ($this->access->isLastActiveAccessManager($user)) {
            throw ValidationException::withMessages([$field => [$message]]);
        }
    }

    public function authenticate(string $email, string $password): User
    {
        $user = User::where('email', $email)->first();

        if (!$user || !Hash::check($password, $user->hashed_password)) {
            throw new \Exception('Email hoặc mật khẩu không chính xác.', 401);
        }

        if ($user->status === 'Inactive') {
            throw new \Exception('Tài khoản của bạn đã bị khóa.', 403);
        }

        return $user;
    }

    /**
     * Tạo mã mới và gửi qua email. Mã chỉ lưu dạng băm, không trả về cho nơi gọi và không ghi log.
     *
     * Email không thuộc tài khoản nào vẫn được tạo bản ghi như thường, chỉ không gửi thư: ba bước quên mật khẩu
     * trả lời giống hệt nhau nên không dò được email nào có thật. Thư gửi sau khi đã trả response để thời gian
     * chờ SMTP (hoặc lỗi gửi thư) cũng không làm lộ điều đó.
     */
    public function sendPasswordResetOtp(string $email): void
    {
        $user = User::where('email', $email)->first();
        $otp = (string) random_int(100000, 999999);
        $hash = Hash::make($otp);

        // Email là khóa duy nhất: mã mới ghi đè mã cũ bằng một câu upsert, nên nhiều yêu cầu cùng lúc
        // (hai tab, bấm lại khi mạng chậm) không chèn trùng. Gặp deadlock hiếm hoi thì thử lại tối đa 3 lần.
        DB::transaction(function () use ($email, $hash) {
            $now = Carbon::now();
            DB::table('password_reset_tokens')->upsert([
                'email'      => $email,
                'token'      => $hash,
                'attempts'   => 0,
                'created_at' => $now,
                'expires_at' => $now->copy()->addMinutes(self::OTP_MINUTES),
            ], ['email'], ['token', 'attempts', 'created_at', 'expires_at']);
        }, 3);

        if (!$user) {
            return;
        }

        $name = $user->name;
        dispatch(static function () use ($email, $otp, $name) {
            try {
                Mail::to($email)->send(new ResetPasswordOtpMail($otp, $name));
            } catch (\Throwable $e) {
                $reason = preg_replace('/\d{6}/', '******', $e->getMessage());
                Log::error('Lỗi khi gửi email OTP: ' . get_class($e) . ': ' . $reason);
            }
        })->afterResponse();
    }

    /**
     * Kiểm tra mã, sai quá OTP_MAX_ATTEMPTS lần thì hủy mã.
     *
     * Mỗi lần thử giữ trước một lượt bằng một câu UPDATE có điều kiện, nên gửi nhiều request song song cũng không
     * đoán được quá số lượt cho phép. Đoán đúng thì trả lại lượt (còn bước đặt mật khẩu kiểm tra lại cùng mã).
     */
    public function verifyOtp(string $email, string $otp): bool
    {
        $query = fn () => DB::table('password_reset_tokens')->where('email', $email);

        $record = $query()->first();
        abort_unless($record, 400, self::OTP_WRONG);

        $claimed = $query()->where('attempts', '<', self::OTP_MAX_ATTEMPTS)->increment('attempts');
        abort_unless($claimed, 400, self::OTP_EXHAUSTED);

        if (!Hash::check($otp, $record->token)) {
            if ((int) $query()->value('attempts') >= self::OTP_MAX_ATTEMPTS) {
                $query()->delete();
                abort(400, self::OTP_EXHAUSTED);
            }
            abort(400, self::OTP_WRONG);
        }

        $query()->decrement('attempts');
        abort_if(Carbon::parse($record->expires_at)->isPast(), 400, 'Mã xác thực đã hết hạn. Vui lòng yêu cầu mã mới.');

        return true;
    }

    /**
     * Xóa các mã đã hết hạn (kể cả mã tạo cho email không có tài khoản). Trả về số mã đã xóa.
     */
    public function pruneExpiredPasswordResetOtps(): int
    {
        return DB::table('password_reset_tokens')->where('expires_at', '<', Carbon::now())->delete();
    }

    /** Đổi mật khẩu bằng mã: mã dùng một lần, mọi phiên đăng nhập cũ bị thu hồi. */
    public function resetPassword(string $email, string $otp, string $newPassword): void
    {
        $this->verifyOtp($email, $otp);

        DB::transaction(function () use ($email, $newPassword) {
            // Hai request cùng mã: chỉ request xóa được bản ghi mới đổi mật khẩu.
            $used = DB::table('password_reset_tokens')->where('email', $email)->delete();
            abort_unless($used, 400, self::OTP_WRONG);

            $user = User::where('email', $email)->first();
            abort_unless($user, 404, 'Không tìm thấy tài khoản người dùng.');

            $user->hashed_password = Hash::make($newPassword);
            $user->save();
            $user->tokens()->delete();
        });
    }

    /**
     * Một trang tài khoản. Lọc, tìm, sắp theo ngày tạo và cắt trang đều làm trong SQL.
     *
     * $filters: page, perPage, order, search (mọi từ phải khớp mã, tên hoặc email), role (id vai trò),
     * status, accountType, dateFrom / dateTo (ngày tạo), focus (email: trả về trang chứa tài khoản đó).
     *
     * @return array{data: array<int, array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function paginateUsers(array $filters): array
    {
        $query = User::with('accessRoles');

        $terms = preg_split('/\s+/u', trim((string) ($filters['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($terms as $term) {
            $query->where(function (Builder $q) use ($term) {
                foreach (['id', 'name', 'email'] as $column) {
                    $this->orWhereContains($q, $column, $term);
                }
            });
        }

        if ($role = $filters['role'] ?? null) {
            $query->whereHas('accessRoles', fn (Builder $q) => $q->where('access_roles.id', $role));
        }
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if ($accountType = $filters['accountType'] ?? null) {
            $query->where('account_type', $accountType);
        }
        $this->whereVietnamDays($query, 'created_at', $filters['dateFrom'] ?? null, $filters['dateTo'] ?? null);

        $page = $this->paginateByTime($query, 'created_at', $filters, 'email');

        return [
            'data'    => $page['items']->map(fn (User $user) => $this->formatUserResponse($user))->values()->all(),
            'total'   => $page['total'],
            'page'    => $page['page'],
            'perPage' => $page['perPage'],
        ];
    }

    /** Toàn bộ tài khoản dạng CSV (nút "Xuất CSV"), mới nhất trước. */
    public function exportCsv(): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Name', 'Email', 'Account type', 'Roles', 'Status'], ',', '"', '');

        $users = User::with('accessRoles')->orderByDesc('created_at')->orderByDesc('id')->lazy(500);
        foreach ($users as $user) {
            fputcsv($handle, [
                $user->name,
                $user->email,
                $user->account_type,
                implode('; ', array_column($user->roleSummaries(), 'name')),
                $user->status ?? 'Active',
            ], ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Vai trò chọn được khi tạo tài khoản (danh sách vai trò động), sắp theo tên.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function assignableRoles(): array
    {
        return AccessRole::orderBy('name')->get(['id', 'name'])
            ->map(fn (AccessRole $role) => ['id' => (string) $role->id, 'name' => $role->name])
            ->all();
    }

    /**
     * Create a user account from validated administrator input.
     *
     * $data['account_type'] là loại danh tính (student|staff); $data['role_id'] (hoặc $data['role']: id, slug
     * hoặc tên vai trò, dùng cho file CSV) là vai trò khởi tạo, không lưu thành cột. Không chọn vai trò thì tài
     * khoản sinh viên nhận vai trò "Sinh viên", tài khoản nhân sự chưa có vai trò nào.
     */
    public function createUser(array $data, ?User $actor = null): User
    {
        return $this->storeUser($data, Hash::make($data['password']), $actor);
    }

    /** Như createUser nhưng mật khẩu đã được băm sẵn (import băm từng phần trên hàng đợi). */
    private function storeUser(array $data, string $hashedPassword, ?User $actor): User
    {
        $role = $this->resolveInitialRole($data['role_id'] ?? $data['role'] ?? null);
        if ($role !== null) {
            $this->assertMayGrantRole($role, $actor);
        }

        $initials = $data['initials'] ?? null;
        if (!$initials && !empty($data['name'])) {
            $initials = mb_strtoupper(mb_substr(trim($data['name']), 0, 2, 'UTF-8'), 'UTF-8');
        }

        // Vai trò khởi tạo được gán khi tạo (User::created → AccessRoleAssigner);
        // quyền chỉ có hiệu lực khi tài khoản Active.
        return User::create([
            'email'           => $data['email'],
            'hashed_password' => $hashedPassword,
            'name'            => $data['name'],
            'initials'        => $initials ?: 'US',
            'account_type'    => $data['account_type'],
            'initial_role'    => $role ? (string) $role->id : null,
            'status'          => $data['status'] ?? 'Active',
            'department'      => $data['department'] ?? null,
        ]);
    }

    /** Tìm vai trò theo id, slug hoặc tên (không phân biệt hoa thường); null nếu không nhập. */
    private function resolveInitialRole(mixed $key): ?AccessRole
    {
        if ($key === null || trim((string) $key) === '') {
            return null;
        }

        $key = trim((string) $key);
        $role = AccessRole::where('id', $key)->orWhere('slug', $key)->first()
            ?? AccessRole::whereRaw('LOWER(name) = ?', [mb_strtolower($key)])->first();

        if ($role === null) {
            throw ValidationException::withMessages(['role_id' => ["Vai trò '{$key}' không tồn tại."]]);
        }

        return $role;
    }

    /** Vai trò có access.manage chỉ người có access.manage mới được cấp. */
    private function assertMayGrantRole(AccessRole $role, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        $sensitive = in_array('access.manage', $role->permissionCodes(), true);
        if ($sensitive && ! $this->access->can($actor, 'access.manage')) {
            throw new HttpException(403, 'Chỉ người có quyền quản lý vai trò mới được cấp vai trò này.');
        }
    }

    /**
     * Find one user by ID or Email.
     */
    public function getUser(string $idOrEmail): User
    {
        return User::where('id', $idOrEmail)->orWhere('email', $idOrEmail)->firstOrFail();
    }

    /**
     * Update the supplied profile fields and optionally replace the password.
     */
    public function updateUser(string $idOrEmail, array $data): User
    {
        $user = $this->getUser($idOrEmail);
        $credentialsChanged = false;

        if (isset($data['status']) && $data['status'] !== 'Active') {
            $this->assertNotLastAccessManager($user, 'status', 'Không thể khóa quản trị viên đang hoạt động cuối cùng.');
        }

        if (array_key_exists('initials', $data) && $data['initials'] === null) {
            unset($data['initials']);
        }

        if (array_key_exists('password', $data)) {
            if ($data['password'] !== null && $data['password'] !== '') {
                $user->hashed_password = Hash::make($data['password']);
                $credentialsChanged = true;
            }
            unset($data['password']);
        }

        $user->fill($data);
        $user->save();

        if ($credentialsChanged || (array_key_exists('status', $data) && $data['status'] !== 'Active')) {
            $user->tokens()->delete();
        }

        return $user->refresh();
    }

    /**
     * Format a user model for Admin frontend response
     */
    public function formatUserResponse(User $user): array
    {
        $joined = $user->created_at ? $user->created_at->format('M d, Y') : 'Unknown';
        $lastActive = $user->last_active ? $user->last_active->format('M d, Y') : ($user->updated_at ? $user->updated_at->format('M d, Y') : 'Unknown');

        return array_merge($user->toArray(), [
            'id'             => $user->id,
            'name'           => $user->name,
            'email'          => $user->email,
            'account_type'   => $user->account_type,
            'roles'          => $user->roleSummaries(),
            'status'         => $user->status ?? 'Active',
            'lastActive'     => $lastActive,
            'last_active'    => $lastActive,
            'joined'         => $joined,
            'detail'         => $user->department ?: '',
        ]);
    }

    /**
     * Update user account status (Active, Inactive)
     */
    public function updateStatus(string $id, string $status): User
    {
        $user = User::findOrFail($id);
        if ($status !== 'Active') {
            $this->assertNotLastAccessManager($user, 'status', 'Không thể khóa quản trị viên đang hoạt động cuối cùng.');
        }
        $user->status = $status;
        $user->save();

        if ($status !== 'Active') {
            $user->tokens()->delete();
        }
        // Vai trò đã được gán từ lúc tạo tài khoản; chuyển sang Active là quyền có hiệu lực (không cần gán lại).
        $this->access->forget($user->id);

        return $user;
    }

    /**
     * Delete user account
     */
    public function deleteUser(string $id): void
    {
        $user = User::findOrFail($id);
        $this->assertNotLastAccessManager($user, 'user_id', 'Không thể xóa quản trị viên đang hoạt động cuối cùng.');
        $user->delete();
    }

    public function resetStudentPassword(string $id, string $password): User
    {
        $user = User::findOrFail($id);

        if (! $user->isStudentAccount()) {
            throw ValidationException::withMessages([
                'user_id' => ['Only student passwords can be reset through this endpoint.'],
            ]);
        }

        $user->hashed_password = Hash::make($password);
        $user->save();
        $user->tokens()->delete();

        return $user->refresh();
    }

    /**
     * Tạo các tài khoản đã đọc từ CSV, tất cả hoặc không gì. Mỗi dòng có sẵn 'hashed_password'
     * (UserImportService băm từng phần trên hàng đợi), nên bước này chỉ còn ghi CSDL.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, User>
     */
    public function insertImportedUsers(array $rows, ?User $actor = null): array
    {
        return DB::transaction(function () use ($rows, $actor): array {
            $users = [];
            foreach ($rows as $row) {
                $users[] = $this->storeUser($row, $row['hashed_password'], $actor);
            }

            return $users;
        });
    }

    /** @var array<string, string|null> lỗi vai trò đã kiểm, theo tên vai trò (trong một request) */
    private array $importRoleErrors = [];

    /**
     * Lỗi của cột role trong một dòng CSV, null nếu hợp lệ: vai trò phải tồn tại và người import phải
     * được phép cấp nó. Kiểm ngay lúc đọc file để báo kèm số dòng.
     */
    public function importRoleError(?string $role, ?User $actor): ?string
    {
        if ($role === null || trim($role) === '') {
            return null;
        }
        $key = mb_strtolower(trim($role));
        if (array_key_exists($key, $this->importRoleErrors)) {
            return $this->importRoleErrors[$key];
        }

        try {
            $resolved = $this->resolveInitialRole($role);
            if ($resolved !== null) {
                $this->assertMayGrantRole($resolved, $actor);
            }
            $error = null;
        } catch (ValidationException $e) {
            $error = collect($e->errors())->flatten()->first();
        } catch (HttpException $e) {
            $error = $e->getMessage();
        }

        return $this->importRoleErrors[$key] = $error;
    }
}
