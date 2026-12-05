<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\User;
use App\Services\UserImportService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    protected UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page'         => ['nullable', 'integer', 'min:1'],
            'per_page'     => ['nullable', 'integer', 'min:1'],
            'order'        => ['nullable', 'in:asc,desc'],
            'search'       => ['nullable', 'string', 'max:255'],
            'role'         => ['nullable', 'string'],
            'status'       => ['nullable', 'in:Active,Inactive'],
            'account_type' => ['nullable', Rule::in(User::ACCOUNT_TYPES)],
            'date_from'    => ['nullable', 'date_format:Y-m-d'],
            'date_to'      => ['nullable', 'date_format:Y-m-d'],
            'focus'        => ['nullable', 'string'],
        ]);

        return response()->json($this->userService->paginateUsers([
            'page'        => $input['page'] ?? null,
            'perPage'     => $input['per_page'] ?? null,
            'order'       => $input['order'] ?? null,
            'search'      => $input['search'] ?? null,
            'role'        => $input['role'] ?? null,
            'status'      => $input['status'] ?? null,
            'accountType' => $input['account_type'] ?? null,
            'dateFrom'    => $input['date_from'] ?? null,
            'dateTo'      => $input['date_to'] ?? null,
            'focus'       => $input['focus'] ?? null,
        ]));
    }

    /** GET /api/admin/users/export: toàn bộ tài khoản dạng CSV. */
    public function export(): Response
    {
        return response($this->userService->exportCsv(), 200, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /api/admin/users/role-options: vai trò chọn được khi tạo tài khoản. */
    public function roleOptions(): JsonResponse
    {
        return response()->json($this->userService->assignableRoles());
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->userService->createUser($request->validated(), $request->user());

        return response()->json($this->userService->formatUserResponse($user), 201);
    }

    public function show(string $id): JsonResponse
    {
        $user = $this->userService->getUser($id);
        return response()->json($this->userService->formatUserResponse($user));
    }

    public function update(UpdateUserRequest $request, string $id): JsonResponse
    {
        $user = $this->userService->updateUser($id, $request->validated());

        return response()->json($this->userService->formatUserResponse($user));
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $request->validate(['status' => 'required|in:Active,Inactive']);
        $user = $this->userService->updateStatus($id, $request->status);

        return response()->json($user);
    }

    public function resetStudentPassword(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8']]);

        $this->userService->resetStudentPassword($id, $data['password']);

        return response()->json(['message' => 'Student password reset successfully']);
    }

    public function importCsv(Request $request, UserImportService $imports): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $uploadedFile = $request->file('file');
        if (strtolower($uploadedFile->getClientOriginalExtension()) !== 'csv') {
            throw ValidationException::withMessages(['file' => ['The uploaded file must be a CSV file.']]);
        }

        $handle = fopen($uploadedFile->getRealPath(), 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => ['The CSV file could not be read.']]);
        }

        try {
            $headers = fgetcsv($handle, 0, ',', '"', '\\');
            if (! is_array($headers)) {
                throw ValidationException::withMessages(['file' => ['The CSV file must include a header row.']]);
            }
            $headers = array_map(static fn ($header) => trim((string) $header), $headers);
            $headers[0] = preg_replace('/^\\xEF\\xBB\\xBF/', '', $headers[0] ?? '');
            $requiredHeaders = ['email', 'password', 'name', 'account_type'];
            if (array_diff($requiredHeaders, $headers) !== []) {
                throw ValidationException::withMessages([
                    'file' => ['CSV header must include email,password,name,account_type (student|staff). Optional columns: role (role name or slug), initials,status,department.'],
                ]);
            }

            $rows = [];
            $errors = [];
            $seenEmails = [];
            $line = 1;
            while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $line++;
                if ($values === [null] || $values === []) {
                    continue;
                }
                if ($line > 1001) {
                    $errors["row_{$line}"] = ['CSV import is limited to 1000 data rows.'];
                    break;
                }

                $row = [];
                foreach ($headers as $index => $header) {
                    if ($header !== '') {
                        $row[$header] = isset($values[$index]) ? trim((string) $values[$index]) : null;
                        if ($row[$header] === '') {
                            $row[$header] = null;
                        }
                    }
                }

                $validator = Validator::make($row, [
                    'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                    'password' => ['required', 'string', 'min:8'],
                    'name' => ['required', 'string', 'max:255'],
                    'initials' => ['nullable', 'string', 'max:10'],
                    'account_type' => ['required', Rule::in(User::ACCOUNT_TYPES)],
                    'role' => ['nullable', 'string', 'max:100'],
                    'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
                    'department' => ['nullable', 'string', 'max:255'],
                ]);

                $normalizedEmail = strtolower((string) ($row['email'] ?? ''));
                if ($normalizedEmail !== '' && isset($seenEmails[$normalizedEmail])) {
                    $errors["row_{$line}"] = ['The email address is duplicated in this CSV file.'];
                    continue;
                }
                if ($normalizedEmail !== '') {
                    $seenEmails[$normalizedEmail] = true;
                }

                $rowErrors = $validator->errors()->all();
                // Vai trò phải tồn tại và người import phải được cấp nó: báo ngay, kèm số dòng.
                if (! $validator->errors()->has('role')) {
                    $roleError = $this->userService->importRoleError($row['role'] ?? null, $request->user());
                    if ($roleError !== null) {
                        $rowErrors[] = $roleError;
                    }
                }
                if ($rowErrors !== []) {
                    $errors["row_{$line}"] = $rowErrors;
                    continue;
                }
                $rows[] = $validator->validated();
            }
        } finally {
            fclose($handle);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['The CSV file contains no user rows.']]);
        }

        // Tạo tài khoản (băm mật khẩu ~0,2 giây/dòng) chạy trên hàng đợi; giao diện hỏi tiến độ qua importStatus.
        return response()->json($imports->start($rows, $request->user()), 202);
    }

    public function importStatus(Request $request, string $importId, UserImportService $imports): JsonResponse
    {
        return response()->json($imports->status($importId, $request->user()));
    }

    public function destroy(string $id): JsonResponse
    {
        $this->userService->deleteUser($id);
        return response()->json(['message' => 'User deleted successfully']);
    }
}
