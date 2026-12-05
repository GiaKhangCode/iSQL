<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\ExamAdmission;
use App\Services\Auth\AuthTokenService;
use App\Services\ExamAdmissionService;
use App\Services\ExamLoginService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Exception;

class AuthController extends Controller
{
    private const INVALID_CREDENTIALS = 'Email hoặc mật khẩu không chính xác.';

    protected UserService $userService;

    protected ExamAdmissionService $examAdmissionService;

    protected ExamLoginService $examLoginService;

    protected AuthTokenService $tokens;

    public function __construct(
        UserService $userService,
        ExamAdmissionService $examAdmissionService,
        ExamLoginService $examLoginService,
        AuthTokenService $tokens,
    ) {
        $this->userService = $userService;
        $this->examAdmissionService = $examAdmissionService;
        $this->examLoginService = $examLoginService;
        $this->tokens = $tokens;
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $accountInput = trim((string) ($request->email ?? $request->input('email', '')));
        $password = (string) $request->input('password', '');

        // 1. First try standard user authentication
        try {
            $user = $this->userService->authenticate($accountInput, $password);
            $token = $this->tokens->issue($user, 'auth-token');

            // Token chỉ nằm trong cookie HttpOnly, không trả trong JSON để JavaScript không đọc được.
            return response()->json([
                'user' => $this->formatAuthUser($user),
            ], 200)->withCookie($this->tokens->cookie($token));
        } catch (Exception $e) {
            // If the user account is locked, return 403 immediately
            if ($e->getCode() === 403 || str_contains($e->getMessage(), 'bị vô hiệu hóa')) {
                return response()->json(['detail' => $e->getMessage()], 403);
            }
            // Otherwise, fall through to check temporary exam admission
        }

        // 2. Check if this is a temporary exam credential (ExamAdmission)
        // Case A: Temporary exam username (exact, case-insensitive, or visually normalized)
        $admission = $this->examLoginService->findAdmission($accountInput);
        if ($admission) {
            return $this->examLoginResponse($request, $admission, $password);
        }

        // Case B: Student entered their school email / MSSV + exam temporary password
        $candidateAdmission = $this->examAdmissionService->findAdmissionByStudentCredentials($accountInput, $password);
        if ($candidateAdmission) {
            return $this->examLoginResponse($request, $candidateAdmission, $password);
        }

        // Không có tài khoản nào để so: vẫn tốn một lần băm để độ trễ không lộ tên nào tồn tại.
        $this->examLoginService->spendHashTime($password);

        return $this->invalidCredentials();
    }

    private function invalidCredentials(): JsonResponse
    {
        return response()->json(['detail' => self::INVALID_CREDENTIALS], 401);
    }

    /**
     * Đăng nhập bằng tài khoản ca thi qua /auth/login. Sai tên hoặc mật khẩu ca thi (401) trả đúng thông báo
     * chung như tài khoản không tồn tại, để không lộ tên ca thi nào có thật. Các lỗi sau khi mật khẩu đúng
     * (ca chưa mở, đã đóng, sinh viên bị khóa...) giữ nguyên vì chỉ người có mật khẩu mới thấy.
     */
    private function examLoginResponse(Request $request, ExamAdmission $admission, string $password): JsonResponse
    {
        try {
            return $this->examLoginService->toResponse(
                $this->examLoginService->loginWithAdmission($request, $admission, $password)
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode() === 401) {
                return $this->invalidCredentials();
            }

            return response()->json(['detail' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            \Log::error('Exam Admission Login Exception: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json(['detail' => 'Đăng nhập ca thi thất bại.'], 400);
        }
    }

    /**
     * POST /api/auth/logout: thu hồi token của thiết bị này và xóa cookie. Luôn trả 204, kể cả khi token đã hết hạn
     * hoặc không có, để trình duyệt chắc chắn bỏ cookie. Cookie ca thi (mã trình duyệt) được giữ lại: xóa nó thì
     * lần đăng nhập lại trong ca sẽ bị coi là trình duyệt mới và phải chờ giám thị duyệt.
     */
    public function logout(Request $request): Response
    {
        $user = $request->user('sanctum');
        if ($user) {
            $this->tokens->revokeCurrent($user);
        }

        return response()->noContent()->withCookie($this->tokens->forgetCookie());
    }

    /** POST /api/auth/logout-all: thu hồi mọi token của tài khoản (đăng xuất khỏi mọi thiết bị). */
    public function logoutAll(Request $request): JsonResponse
    {
        $revoked = $this->tokens->revokeAll($request->user());

        return response()->json(['revoked' => $revoked])->withCookie($this->tokens->forgetCookie());
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $payload = $this->formatAuthUser($user);
        $token = $user?->currentAccessToken();
        if ($token && is_string($token->name) && str_starts_with($token->name, 'exam:')) {
            $parts = explode(':', $token->name);
            if (!empty($parts[1])) {
                $payload['examSessionId'] = $parts[1];
                $payload['exam_session_id'] = $parts[1];
            }
        }
        return response()->json($payload);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'email'      => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id, 'id')],
            'name'       => ['sometimes', 'required', 'string', 'max:255'],
            'initials'   => ['sometimes', 'nullable', 'string', 'max:10'],
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updated = $this->userService->updateUser($user->id, $data);
        return response()->json($this->formatAuthUser($updated));
    }

    protected function formatAuthUser(\App\Models\User $user): array
    {
        return $user->toAuthArray();
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        try {
            $this->userService->sendPasswordResetOtp($request->email);
            return response()->json([
                'message' => 'Nếu email thuộc về một tài khoản, mã xác thực đã được gửi đến email đó.',
            ], 200);
        } catch (\Throwable $e) {
            // Thông báo của lỗi CSDL chép nguyên câu lệnh kèm giá trị (email, bản băm của mã): chỉ ghi mã lỗi.
            // Lỗi khác vẫn ghi thông báo nhưng che mọi dãy 6 số.
            $reason = $e instanceof \Illuminate\Database\QueryException
                ? 'SQLSTATE ' . $e->getCode() . ' (driver ' . ($e->errorInfo[1] ?? '?') . ')'
                : preg_replace('/\d{6}/', '******', $e->getMessage());
            \Illuminate\Support\Facades\Log::error('Lỗi khi tạo mã OTP: ' . get_class($e) . ': ' . $reason);
            return response()->json([
                'detail' => 'Không thể gửi email OTP. Vui lòng thử lại sau hoặc liên hệ quản trị viên.',
            ], 500);
        }
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $this->userService->verifyOtp($request->email, $request->otp);

        return response()->json(['message' => 'Xác thực mã OTP thành công.'], 200);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->userService->resetPassword($request->email, $request->otp, $request->password);

        return response()->json(['message' => 'Đặt lại mật khẩu thành công. Vui lòng đăng nhập lại.'], 200);
    }
}
