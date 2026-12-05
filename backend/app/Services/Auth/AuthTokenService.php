<?php

namespace App\Services\Auth;

use App\Models\User;
use DateTimeInterface;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cấp, giao và thu hồi token đăng nhập (Sanctum personal access token).
 *
 * Token không trả trong JSON mà nằm trong cookie HttpOnly `isql_token`, nên mã JavaScript (kể cả mã độc chèn qua
 * XSS) không đọc được. Middleware AuthenticateWithTokenCookie chép cookie vào header `Authorization` để
 * `auth:sanctum` xác thực như cũ; header `Bearer` gửi thẳng (Postman, test) vẫn dùng được.
 */
class AuthTokenService
{
    public const COOKIE = 'isql_token';

    /** Cookie chỉ gửi kèm request tới API, không gửi khi tải trang hay file tĩnh. */
    public const COOKIE_PATH = '/api';

    /**
     * Tạo token mới. Ngoài `expiresAt`, mọi token còn bị giới hạn bởi `sanctum.expiration` (tính từ lúc tạo).
     */
    public function issue(User $user, string $name, ?DateTimeInterface $expiresAt = null): string
    {
        return $user->createToken($name, ['*'], $expiresAt)->plainTextToken;
    }

    /**
     * Cookie chứa token. `minutes` mặc định theo `sanctum.expiration`; 0 = cookie phiên (mất khi đóng trình duyệt).
     */
    public function cookie(string $token, ?int $minutes = null): Cookie
    {
        $minutes ??= (int) (config('sanctum.expiration') ?? 0);

        return cookie(
            self::COOKIE,
            $token,
            max(0, $minutes),
            self::COOKIE_PATH,
            null,
            (bool) config('session.secure'),
            true,   // HttpOnly
            false,  // raw
            'Lax',
        );
    }

    /** Cookie hết hạn ngay, để trình duyệt xóa token đang giữ. */
    public function forgetCookie(): Cookie
    {
        return cookie()->forget(self::COOKIE, self::COOKIE_PATH);
    }

    /** Thu hồi token của request hiện tại (đăng xuất trên thiết bị này). */
    public function revokeCurrent(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    /** Thu hồi mọi token của tài khoản (đăng xuất khỏi mọi thiết bị). Trả về số token đã xóa. */
    public function revokeAll(User $user): int
    {
        return $user->tokens()->delete();
    }
}
