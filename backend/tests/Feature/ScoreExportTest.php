<?php

namespace Tests\Feature;

use App\Models\AccessRole;
use App\Models\Assignment;
use App\Models\ClassEnrollment;
use App\Models\ClassModel;
use App\Models\Examination;
use App\Models\Problem;
use App\Models\StudentIdentity;
use App\Models\Submission;
use App\Models\User;
use App\Services\Access\AccessControlService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AccountFixture;
use Tests\TestCase;

/**
 * Xuất bảng điểm lớp (trang Thống kê lớp): phạm vi lớp, cách tính điểm thang 10 và cột ca thi chưa công bố.
 */
class ScoreExportTest extends TestCase
{
    use DatabaseTransactions;

    private User $teacher;
    private ClassModel $class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = $this->makeUser('instructor', ['statistics.view']);
        $this->class = ClassModel::create(['id' => 'se-' . uniqid(), 'course' => 'SE course', 'theory_class' => 'SE.1', 'term' => 'HK1', 'instructor_id' => $this->teacher->id]);
    }

    private function makeUser(string $type, ?array $permissions = null): User
    {
        $user = User::create([
            'name' => 'SE ' . uniqid(), 'email' => 'se_' . uniqid() . '@uit.edu.vn', 'hashed_password' => Hash::make('password123'),
            ...AccountFixture::for($type), 'status' => 'Active', 'initials' => 'SE',
        ]);
        if ($permissions !== null) {
            DB::table('user_access_roles')->where('user_id', $user->id)->delete();
            $role = AccessRole::create(['name' => 'SE role ' . uniqid()]);
            $role->syncPermissions($permissions);
            $user->accessRoles()->attach($role->id);
            app(AccessControlService::class)->forget();
        }

        return $user;
    }

    private function enrol(string $code): User
    {
        $student = $this->makeUser('student');
        StudentIdentity::create(['user_id' => $student->id, 'student_code' => $code]);
        ClassEnrollment::create(['class_id' => $this->class->id, 'student_id' => $student->id, 'role' => 'student', 'joined_at' => now()]);

        return $student;
    }

    private function problem(): Problem
    {
        return Problem::create([
            'number' => 'SE-' . strtoupper(substr(uniqid(), -8)), 'title' => 'SE problem', 'difficulty' => 'Easy',
            'description' => 'd', 'requirements' => 'r', 'practice_listed' => false, 'creator_id' => $this->teacher->id,
        ]);
    }

    /** @param array<int, array{0: Problem, 1: float}> $problems */
    private function activity(string $title, array $problems, array $extra = []): Assignment
    {
        $activity = Assignment::create([
            'title' => $title, 'instructor_id' => $this->teacher->id, 'published' => true,
            'opens' => now()->subDay(), 'closes' => now()->addDay(), ...$extra,
        ]);
        foreach ($problems as $index => [$problem, $points]) {
            $activity->problems()->attach($problem->id, ['points' => $points, 'order_index' => $index + 1]);
        }
        DB::table('assignment_classes')->insert(['id' => 'sec-' . uniqid(), 'assignment_id' => $activity->id, 'class_id' => $this->class->id]);

        return $activity;
    }

    private function submit(User $student, Assignment $activity, Problem $problem, float $score, ?float $evaluated = null, string $source = 'Assignments', int $minutesAgo = 10): Submission
    {
        return Submission::create([
            'id' => (string) Str::uuid(), 'user_id' => $student->id, 'problem_id' => $problem->id, 'source' => $source,
            'context' => $activity->id, 'result' => 'Partial', 'score' => $score, 'evaluated_score' => $evaluated,
            'submitted_at' => now()->subMinutes($minutesAgo), 'query_text' => 'SELECT 1',
        ]);
    }

    private function export(array $activityIds): array
    {
        Sanctum::actingAs($this->teacher);

        return $this->getJson('/api/teacher/statistics/score-export?' . http_build_query([
            'class_id' => $this->class->id, 'activity_ids' => $activityIds,
        ]))->assertOk()->json();
    }

    private function scoresByCode(array $data): array
    {
        return collect($data['students'])->mapWithKeys(fn ($row) => [$row['studentCode'] => $row['scores']])->all();
    }

    public function test_options_list_only_the_teachers_classes_with_their_activities(): void
    {
        $activity = $this->activity('SE bài 1', [[$this->problem(), 10]]);
        $otherTeacher = $this->makeUser('instructor');
        ClassModel::create(['id' => 'se-other-' . uniqid(), 'course' => 'Other', 'theory_class' => 'O.1', 'term' => 'HK1', 'instructor_id' => $otherTeacher->id]);

        Sanctum::actingAs($this->teacher);
        $classes = collect($this->getJson('/api/teacher/statistics/score-export/options')->assertOk()->json('classes'));

        $this->assertTrue($classes->every(fn ($class) => !str_starts_with($class['id'], 'se-other-')), 'Lớp của giảng viên khác không được hiện');
        $mine = $classes->firstWhere('id', $this->class->id);
        $this->assertSame([$activity->id], array_column($mine['activities'], 'id'));
    }

    public function test_scores_use_best_attempt_manual_grade_missing_problems_as_zero_and_blank_when_nothing_submitted(): void
    {
        [$p1, $p2] = [$this->problem(), $this->problem()];
        $activity = $this->activity('SE bài nhiều bài toán', [[$p1, 10], [$p2, 30]]);
        $full = $this->enrol('SE001');
        $partial = $this->enrol('SE002');
        $graded = $this->enrol('SE003');
        $this->enrol('SE004');                                         // không nộp gì

        $this->submit($full, $activity, $p1, 4, minutesAgo: 30);
        $this->submit($full, $activity, $p1, 10, minutesAgo: 20);      // lần cao nhất được tính
        $this->submit($full, $activity, $p1, 6, minutesAgo: 5);        // nộp sau nhưng thấp hơn
        $this->submit($full, $activity, $p2, 15);
        $this->submit($partial, $activity, $p2, 30);                   // thiếu bài toán 1 → tính 0
        $this->submit($graded, $activity, $p1, 2, evaluated: 9);       // điểm chấm tay được ưu tiên
        $this->submit($graded, $activity, $p2, 30);

        $scores = $this->scoresByCode($this->export([$activity->id]));

        $this->assertEquals(6.25, $scores['SE001'][$activity->id]);    // (10 + 15) / 40
        $this->assertEquals(7.5, $scores['SE002'][$activity->id]);     // (0 + 30) / 40
        $this->assertEquals(9.75, $scores['SE003'][$activity->id]);    // (9 + 30) / 40
        $this->assertNull($scores['SE004'][$activity->id]);
    }

    public function test_question_saves_and_practice_do_not_count(): void
    {
        $problem = $this->problem();
        $activity = $this->activity('SE bài một bài toán', [[$problem, 10]]);
        $student = $this->enrol('SE010');
        $saved = $this->submit($student, $activity, $problem, 10);
        DB::table('workspace_submission_results')->insert([
            'submission_id' => $saved->id,
            'sections'      => json_encode([['part' => 'DDL', '_questionSubmission' => ['part' => 'DDL', 'questionId' => 'q1']]]),
        ]);
        $this->submit($student, $activity, $problem, 10, source: 'Practice');

        $this->assertNull($this->scoresByCode($this->export([$activity->id]))['SE010'][$activity->id]);
    }

    public function test_unpublished_or_ungraded_exam_columns_are_blank(): void
    {
        $problem = $this->problem();
        $examination = Examination::create(['title' => 'SE exam ' . uniqid(), 'exam_date' => now()->toDateString(), 'owner_id' => $this->teacher->id]);
        $hidden = $this->activity('SE ca chưa công bố', [[$problem, 10]], ['examination_id' => $examination->id, 'show_scores_after_submit' => false]);
        $ungraded = $this->activity('SE ca chưa chấm xong', [[$problem, 10]], ['examination_id' => $examination->id, 'show_scores_after_submit' => true]);
        $released = $this->activity('SE ca đã công bố', [[$problem, 10]], ['examination_id' => $examination->id, 'show_scores_after_submit' => true]);
        $a = $this->enrol('SE020');
        $b = $this->enrol('SE021');
        foreach ([$hidden, $ungraded, $released] as $exam) {
            $this->submit($a, $exam, $problem, 8, evaluated: 7, source: 'ExamSession');
        }
        $this->submit($b, $ungraded, $problem, 5, source: 'ExamSession');   // chưa chấm tay
        $this->submit($b, $released, $problem, 5, evaluated: 6, source: 'ExamSession');

        $data = $this->export([$hidden->id, $ungraded->id, $released->id]);
        $notes = collect($data['activities'])->pluck('note', 'id');
        $this->assertSame('unpublished', $notes[$hidden->id]);
        $this->assertSame('ungraded', $notes[$ungraded->id]);
        $this->assertNull($notes[$released->id]);

        $scores = $this->scoresByCode($data);
        $this->assertNull($scores['SE020'][$hidden->id]);
        $this->assertNull($scores['SE020'][$ungraded->id]);
        $this->assertEquals(7.0, $scores['SE020'][$released->id]);
        $this->assertEquals(6.0, $scores['SE021'][$released->id]);
    }

    public function test_other_teachers_class_and_foreign_activities_are_refused(): void
    {
        $activity = $this->activity('SE bài lớp mình', [[$this->problem(), 10]]);
        $foreign = Assignment::create(['title' => 'SE bài lớp khác', 'instructor_id' => $this->teacher->id, 'published' => true, 'opens' => now(), 'closes' => now()->addDay()]);

        $stranger = $this->makeUser('instructor', ['statistics.view']);
        Sanctum::actingAs($stranger);
        $this->getJson('/api/teacher/statistics/score-export?' . http_build_query(['class_id' => $this->class->id, 'activity_ids' => [$activity->id]]))
            ->assertStatus(404);

        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/teacher/statistics/score-export?' . http_build_query(['class_id' => $this->class->id, 'activity_ids' => [$foreign->id]]))
            ->assertStatus(422);
        $this->getJson('/api/teacher/statistics/score-export?' . http_build_query(['class_id' => $this->class->id]))
            ->assertStatus(422);

        $noPermission = $this->makeUser('instructor', ['practice.solve']);
        Sanctum::actingAs($noPermission);
        $this->getJson('/api/teacher/statistics/score-export/options')->assertStatus(403);
    }
}
