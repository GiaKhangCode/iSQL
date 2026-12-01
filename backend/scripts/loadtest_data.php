<?php

/**
 * Dữ liệu tạm cho đo tải (load-tests/isql.js). Chỉ chạy trên máy dev: ghi vào MySQL và sandbox đang cấu hình.
 *
 *   docker exec -u www-data isql_php php scripts/loadtest_data.php <lệnh> [tham số]
 *
 *   count            số dòng từng bảng MySQL (so trước và sau để chắc đã dọn sạch)
 *   setup [N]        N tài khoản loadtest_*, một bài thi tạm sao từ một bài thi có sẵn; ghi storage/app/loadtest.json
 *   reset            xóa lượt làm, bài nộp và schema bài làm của các tài khoản tạm (để nộp lại)
 *   report [giây]    chờ worker chấm xong (tối đa số giây, mặc định 900) rồi liệt kê điểm và câu không đạt
 *   cleanup          reset rồi xóa toàn bộ dữ liệu tạm
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Assignment;
use App\Models\Problem;
use App\Models\User;
use App\Services\SqlServer\SandboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

const ACTIVITY = 'loadtest-exam-activity';
const DOMAIN = '@loadtest.local';
/** Số hiệu bài toán của bài thi mẫu (QLPT, 4 mã đề) do UitExaminationSeeder tạo; ID đổi sau mỗi lần seed lại. */
const TEMPLATE_PROBLEM = 'QLPT';

if (!app()->environment('local')) {
    fwrite(STDERR, "Chỉ chạy với APP_ENV=local.\n");
    exit(1);
}

$command = $argv[1] ?? '';
$dataFile = storage_path('app/loadtest.json');

function testUserIds(): array
{
    return User::where('email', 'like', 'loadtest\_%' . DOMAIN)->pluck('id')->all();
}

function counts(): void
{
    foreach (DB::select('SHOW TABLES') as $row) {
        $table = array_values((array) $row)[0];
        echo $table . ' ' . DB::table($table)->count() . PHP_EOL;
    }
}

function resetRuns(): void
{
    $ids = testUserIds();
    if ($ids === []) {
        return;
    }

    $sandbox = app(SandboxService::class);
    $problemIds = DB::table('assignment_problems')->where('assignment_id', ACTIVITY)->pluck('problem_id');
    $pdo = DB::connection('sqlsrv')->getPdo();
    $dropped = 0;
    foreach ($ids as $userId) {
        foreach ($problemIds as $problemId) {
            $schema = $sandbox->studentSchemaName($userId, ACTIVITY, $problemId);
            if ($sandbox->schemaExists($pdo, $schema)) {
                $dropped += $sandbox->dropSchema($schema) ? 1 : 0;
            }
        }
    }

    $submissionIds = DB::table('submissions')->whereIn('user_id', $ids)->pluck('id')->all();
    foreach (['workspace_submission_results', 'submission_grade_logs', 'submission_grades'] as $table) {
        DB::table($table)->whereIn('submission_id', $submissionIds)->delete();
    }
    DB::table('submissions')->whereIn('user_id', $ids)->delete();
    DB::table('activity_attempts')->whereIn('user_id', $ids)->delete();
    echo 'reset: ' . count($submissionIds) . " bài nộp, {$dropped} schema bài làm đã xóa\n";
}

function report(int $timeout): void
{
    $ids = testUserIds();
    $deadline = time() + $timeout;
    do {
        $pending = DB::table('activity_attempts')->whereIn('user_id', $ids)
            ->where('status', 'submitted')->where('grading_status', 'pending')->count();
        if ($pending === 0 || time() >= $deadline) {
            break;
        }
        sleep(3);
    } while (true);

    $attempts = DB::table('activity_attempts')->whereIn('user_id', $ids)->where('status', 'submitted')->get();
    echo 'lượt nộp: ' . $attempts->count() . '; trạng thái: ' . json_encode($attempts->countBy('grading_status')) . PHP_EOL;
    if ($attempts->isNotEmpty()) {
        $first = $attempts->min('submitted_at');
        $last = $attempts->max('updated_at');
        echo 'từ lượt nộp đầu đến lượt chấm cuối: ' . (strtotime($last) - strtotime($first)) . " giây
";
        foreach ($attempts->whereNotNull('grading_error') as $a) {
            echo '  lỗi: ' . mb_substr($a->grading_error, 0, 200) . PHP_EOL;
        }
    }

    $rows = DB::table('submissions as s')->join('users as u', 'u.id', '=', 's.user_id')
        ->join('workspace_submission_results as w', 'w.submission_id', '=', 's.id')
        ->whereIn('s.user_id', $ids)->orderBy('u.email')->get(['u.email', 's.score', 'w.sections']);
    echo 'bài nộp: ' . $rows->count() . '; đạt 10 điểm: ' . $rows->filter(fn ($r) => (float) $r->score === 10.0)->count() . PHP_EOL;
    foreach ($rows as $row) {
        foreach (json_decode($row->sections, true) as $section) {
            foreach ($section['questions'] as $question) {
                if ($question['status'] !== 'Accepted') {
                    echo substr($row->email, 0, 11) . " score={$row->score} {$section['part']} {$question['id']} {$question['status']}: "
                        . mb_substr((string) $question['message'], 0, 120) . PHP_EOL;
                }
            }
        }
    }
}

function cleanup(string $dataFile): void
{
    resetRuns();
    $ids = testUserIds();

    DB::transaction(function () use ($ids) {
        DB::table('personal_access_tokens')->whereIn('tokenable_id', $ids)->delete();
        // Mọi bảng còn lại có cột trỏ tới người dùng; ID của tài khoản tạm không trùng dữ liệu thật.
        $columns = DB::select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('user_id', 'student_id', 'actor_id', 'recipient_id')"
        );
        foreach ($columns as $column) {
            DB::table($column->t)->whereIn($column->c, $ids)->delete();
        }
        DB::table('assignment_problems')->where('assignment_id', ACTIVITY)->delete();
        DB::table('exam_access_states')->where('session_id', ACTIVITY)->delete();
        DB::table('assignments')->where('id', ACTIVITY)->delete();
        User::whereIn('id', $ids)->delete();
    });

    if (is_file($dataFile)) {
        unlink($dataFile);
    }
    echo 'cleanup: ' . count($ids) . " tài khoản tạm đã xóa\n";
}

function setup(int $total, string $dataFile): void
{
    if (testUserIds() !== [] || Assignment::find(ACTIVITY)) {
        throw new RuntimeException('Dữ liệu tạm đã tồn tại; chạy cleanup trước.');
    }

    // Ca thi sớm nhất của bài toán mẫu có chia mã đề.
    $member = DB::table('assignment_problems as m')
        ->join('assignments as a', 'a.id', '=', 'm.assignment_id')
        ->join('problems as p', 'p.id', '=', 'm.problem_id')
        ->whereNotNull('a.examination_id')
        ->where('p.number', TEMPLATE_PROBLEM)
        ->where('m.question_selection', 'like', '%_variants%')
        ->orderBy('a.opens')->orderBy('a.id')
        ->first(['m.*']);
    if (!$member) {
        throw new RuntimeException('Chưa có bài thi mẫu; chạy các seeder Uit* (xem load-tests/README.md).');
    }
    $template = Assignment::findOrFail($member->assignment_id);
    $problem = Problem::with(['sqlSolutions', 'stageExercises'])->findOrFail($member->problem_id);
    $variants = json_decode($member->question_selection, true)['_variants'];

    $answers = ['SQL' => $problem->sqlSolutions->pluck('query', 'id')->all()];
    foreach ($problem->stageExercises as $exercise) {
        foreach ($exercise->config['questions'] ?? [] as $question) {
            $answers[strtoupper($exercise->part)][$question['id']] = (string) ($question['answer'] ?? '');
        }
    }

    $users = [];
    DB::transaction(function () use ($total, $template, $member, $variants, $answers, &$users) {
        $activity = $template->replicate();
        $activity->forceFill([
            'id' => ACTIVITY,
            'title' => 'LOADTEST (dữ liệu tạm)',
            'examination_id' => null,
            'session_index' => null,
            'instructor_id' => null,
            'admission_required' => false,
            'published' => true,
            'exam_mode' => true,
            'opens' => now()->subHour(),
            'closes' => now()->addHours(8),
        ])->save();

        $row = (array) $member;
        $row['id'] = (string) Str::uuid();
        $row['assignment_id'] = ACTIVITY;
        DB::table('assignment_problems')->insert($row);

        $hash = Hash::make(Str::random(32));
        for ($i = 1; $i <= $total; $i++) {
            $user = User::create([
                'id' => (string) Str::uuid(),
                'email' => sprintf('loadtest_%02d%s', $i, DOMAIN),
                'name' => sprintf('Load Test %02d', $i),
                'initials' => 'LT',
                'hashed_password' => $hash,
                'account_type' => User::ACCOUNT_STUDENT,
                'status' => 'Active',
            ]);
            DB::table('assignment_students')->insert(['assignment_id' => ACTIVITY, 'student_id' => $user->id]);

            $variant = $variants[($i - 1) % count($variants)];
            $admissionId = (string) Str::uuid();
            DB::table('exam_admissions')->insert([
                'id' => $admissionId,
                'session_id' => ACTIVITY,
                'student_id' => $user->id,
                'username' => sprintf('loadtest_%02d', $i),
                'hashed_password' => $hash,
                'variant_code' => $variant['code'],
                'status' => 'claimed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            // Để /exam-auth/status làm đúng việc như lúc thi thật (đọc và ghi last_seen_at).
            DB::table('exam_browser_sessions')->insert([
                'id' => (string) Str::uuid(),
                'admission_id' => $admissionId,
                'session_id' => ACTIVITY,
                'student_id' => $user->id,
                'browser_code' => 'LT' . strtoupper(Str::random(10)),
                'status' => 'active',
                'started_at' => now(),
                'last_seen_at' => now(),
            ]);

            $mine = [];
            foreach ($variant['questions'] as $part => $questionIds) {
                foreach ($questionIds as $questionId) {
                    $mine[$part][$questionId] = $answers[$part][$questionId] ?? '';
                }
            }
            $users[] = ['token' => $user->createToken('loadtest')->plainTextToken, 'answers' => $mine];
        }
    });

    file_put_contents($dataFile, json_encode([
        'activityId' => ACTIVITY,
        'problemId' => $problem->id,
        'users' => $users,
    ], JSON_UNESCAPED_UNICODE));
    echo "setup: {$total} tài khoản, bài toán {$problem->number}\n";
}

match ($command) {
    'count' => counts(),
    'setup' => setup((int) ($argv[2] ?? 20), $dataFile),
    'reset' => resetRuns(),
    'report' => report((int) ($argv[2] ?? 900)),
    'cleanup' => cleanup($dataFile),
    default => print("Lệnh: count | setup [N] | reset | report [giây] | cleanup\n"),
};
