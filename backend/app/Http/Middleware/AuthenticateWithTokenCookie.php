<?php

namespace App\Http\Middleware;

use App\Services\Auth\AuthTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dùng token trong cookie HttpOnly `isql_token` cho `auth:sanctum` (chạy đầu nhóm middleware `api`).
 *
 * - Request đã có header `Authorization: Bearer ...` thì giữ nguyên, không đụng tới cookie.
 * - Ngược lại, nếu có cookie thì chép thành header `Bearer` để Sanctum xác thực như trước.
 *
 * Chống CSRF: trình duyệt tự gửi cookie, nên với method thay đổi dữ liệu (POST, PUT, PATCH, DELETE) request
 * phải đến từ origin tin cậy (`cors.allowed_origins` hoặc `app.url`), xét theo header `Origin`, thiếu thì `Referer`.
 * Lớp này bổ sung cho `SameSite=Lax` của cookie.
 */
class AuthenticateWithTokenCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookies->get(AuthTokenService::COOKIE);

        if (is_string($token) && $token !== '' && !$request->bearerToken()) {
            if (!$request->isMethodSafe() && !$this->fromTrustedOrigin($request)) {
                return response()->json([
                    'message' => 'Yêu cầu không đến từ trang iSQL.',
                    'detail'  => 'Yêu cầu không đến từ trang iSQL.',
                ], 403);
            }

            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        return $next($request);
    }

    private function fromTrustedOrigin(Request $request): bool
    {
        $origin = $this->originOf((string) $request->headers->get('Origin', ''))
            ?? $this->originOf((string) $request->headers->get('Referer', ''));

        return $origin !== null && in_array($origin, $this->trustedOrigins(), true);
    }

    /** @return array<int, string> */
    private function trustedOrigins(): array
    {
        $origins = array_merge(
            (array) config('cors.allowed_origins', []),
            [(string) config('app.url', '')],
        );

        return array_values(array_filter(
            array_map(fn ($origin) => $this->originOf((string) $origin), $origins),
            fn ($origin) => $origin !== null,
        ));
    }

    /** `scheme://host[:port]` viết thường, hoặc null nếu không phải URL http(s) hợp lệ. */
    private function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
