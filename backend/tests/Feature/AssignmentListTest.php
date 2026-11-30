<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\ClassModel;
use App\Models\ExamRegrade;
use App\Models\User;
use App\Models\WorkspaceSubmissionResult;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GradingFixtures;
use Tests\Concerns\UsesDefaultRolePermissions;
use Tests\TestCase;

/**
 * Đặc tả GET /api/assignments (phân trang, lọc, tìm) và GET /api/assignments/{id}/submissions (phân trang bảng kết quả).
 * Giảng viên của test là tài khoản mới nên phạm vi chỉ gồm bài của chính test.
 */
class AssignmentListTest extends TestCase
{
    use DatabaseTransactions;
    use GradingFixtures;
    use UsesDefaultRolePermissions;

    private User $teacher;
    private ClassModel $class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->teacher = $this->makeAccount('instructor');
        $this->class = ClassModel::create([
            'id' => 'AL_' . strtoupper(uniqid()), 'course' => 'Môn Đặc Tả ' . uniqid(), 'term' => 'T',
            'instructor_id' => $this->teacher->id, 'status' => 'Active',
        ]);
        Sanctum::actingAs($this->teacher);
    }

    private function activity(string $title, string $created, array $overrides = [], bool $withClass = true): Assignment
    {
        $activity = $this->makeActivity($this->teacher, array_merge(['title' => $title, 'published' => true, 'opens' => null, 'closes' => null], $overrides));
        $activity->forceFill(['created_at' => $created])->save();
        if ($withClass) {
            $activity->classes()->attach($this->class->id);
        }

        return $activity;
    }

    private function page(string $query = ''): array
    {
        return $this->getJson('/api/assignments?' . ltrim($query, '&'))->assertOk()->json();
    }

    private function titles(string $query = ''): array
    {
        return array_column($this->page($query)['data'], 'title');
    }

    public function test_pages_by_creation_date_and_reports_the_scope(): void
    {
        foreach (range(1, 5) as $i) {
            $this->activity("Bài {$i}", "2026-03-0{$i} 10:00:00");
        }

        $second = $this->page('per_page=2&page=2');
        $this->assertSame(['Bài 3', 'Bài 2'], array_column($second['data'], 'title'));
        $this->assertSame([5, 2, 2, 5], [$second['total'], $second['page'], $second['perPage'], $second['scopeTotal']]);
        $this->assertSame([$this->class->course], $second['classOptions']);
        $this->assertSame(['Bài 1', 'Bài 2'], $this->titles('per_page=2&order=asc'));

        // Từ tìm có thể khớp cả mã bài hay mã lớp (ngẫu nhiên) nên chỉ lọc theo ngày và một từ trong tên.
        $filtered = $this->page('date_from=2026-03-04&date_to=2026-03-04&search=bai');
        $this->assertSame([1, 5], [$filtered['total'], $filtered['scopeTotal']]);
        $this->getJson('/api/assignments?status=Khac')->assertStatus(422);
    }

    public function test_status_filter_matches_the_displayed_status(): void
    {
        $this->activity('Nháp', '2026-03-01', ['published' => false]);
        $this->activity('Sắp mở', '2026-03-02', ['opens' => now()->addDay(), 'closes' => now()->addDays(2)]);
        $this->activity('Đã đóng', '2026-03-03', ['opens' => now()->subDays(2), 'closes' => now()->subDay()]);
        $this->activity('Đang mở', '2026-03-04', ['opens' => now()->subDay(), 'closes' => now()->addDay()]);
        $this->activity('Không hạn', '2026-03-05');

        foreach (['Draft' => ['Nháp'], 'Scheduled' => ['Sắp mở'], 'Closed' => ['Đã đóng'], 'Open' => ['Không hạn', 'Đang mở']] as $status => $expected) {
            $rows = $this->page("status={$status}")['data'];
            $this->assertSame($expected, array_column($rows, 'title'), $status);
            $this->assertSame([$status], array_values(array_unique(array_column($rows, 'status'))), $status);
        }
    }

    public function test_kind_and_class_filters(): void
    {
        $this->activity('Bài tập', '2026-03-01');
        $this->activity('Ca thi', '2026-03-02', ['examination_id' => 'EX-' . uniqid()]);
        $free = $this->activity('Không lớp', '2026-03-03', [], false);
        $free->selectedStudents()->attach($this->makeStudent()->id);

        $this->assertSame(['Ca thi'], $this->titles('kind=exams'));
        $this->assertSame(['Không lớp', 'Bài tập'], $this->titles('kind=assignments'));
        $this->assertSame(['Bài tập'], $this->titles('kind=assignments&class_name=' . urlencode($this->class->course)));
        $this->assertSame(['Không lớp'], $this->titles('class_name=' . urlencode('Selected students')));
        $this->assertSame(['Ca thi', 'Bài tập'], $this->titles('class_id=' . $this->class->id));
        $this->assertSame(['Ca thi', 'Bài tập'], $this->titles('search=' . urlencode('mon dac ta')));
        $this->assertSame([$this->class->course, 'Selected students'], $this->page()['classOptions']);
    }

    public function test_review_filter_agrees_with_the_awaiting_column(): void
    {
        $problem = $this->makeProblem();
        $make = function (string $title, array $submissions, bool $regrade = false) use ($problem) {
            static $day = 0;
            $day++;
            $activity = $this->activity($title, "2026-03-0{$day}", ['examination_id' => 'EX-' . uniqid()]);
            $activity->problems()->attach($problem->id, ['points' => 10, 'order_index' => 1]);
            $student = $this->makeStudent();
            $this->class->students()->syncWithoutDetaching([$student->id => ['role' => 'Member', 'joined_at' => now()]]);
            foreach ($submissions as $i => [$evaluated, $questionOnly]) {
                $sub = $this->makeSubmission($student, $problem, $activity, [
                    'source' => 'ExamSession', 'evaluated_score' => $evaluated, 'submitted_at' => now()->subHours(10 - $i),
                ]);
                if ($questionOnly) {
                    WorkspaceSubmissionResult::updateOrCreate(['submission_id' => $sub->id], ['sections' => [['_questionSubmission' => ['part' => 'SQL']]]]);
                }
            }
            if ($regrade) {
                ExamRegrade::create([
                    'id' => (string) Str::uuid(), 'activity_id' => $activity->id, 'student_id' => $student->id,
                    'assigned_instructor_id' => $this->teacher->id, 'assigned_by' => $this->teacher->id, 'assigned_at' => now(),
                ]);
            }

            return $activity;
        };

        $make('Chưa chấm', [[null, false]]);
        $make('Đã chấm', [[8, false]]);
        $make('Lượt cũ chưa chấm', [[null, false], [8, false]]);
        $make('Lượt mới chưa chấm', [[8, false], [null, false]]);
        $make('Chỉ lưu câu', [[8, false], [null, true]]);
        $make('Chờ phúc khảo', [[8, false]], true);
        $this->activity('Chưa ai nộp', '2026-03-09');

        $awaiting = $this->page('review=awaiting');
        $reviewed = $this->page('review=reviewed');
        $this->assertEqualsCanonicalizing(['Chưa chấm', 'Lượt mới chưa chấm', 'Chờ phúc khảo'], array_column($awaiting['data'], 'title'));
        $this->assertEqualsCanonicalizing(['Đã chấm', 'Lượt cũ chưa chấm', 'Chỉ lưu câu', 'Chưa ai nộp'], array_column($reviewed['data'], 'title'));
        foreach ($awaiting['data'] as $row) {
            $this->assertSame(1, $row['awaiting'], $row['title']);
        }
        foreach ($reviewed['data'] as $row) {
            $this->assertSame(0, $row['awaiting'], $row['title']);
        }
    }

    public function test_activity_results_are_paged_filtered_and_summarised(): void
    {
        $problem = $this->makeProblem();
        $activity = $this->activity('Kết quả', '2026-03-01');
        $activity->problems()->attach($problem->id, ['points' => 10, 'order_index' => 1]);
        $students = [];
        foreach (['Đỗ An', 'Lê Bình', 'Võ Cường'] as $name) {
            $student = $this->makeStudent();
            $student->update(['name' => $name]);
            $this->class->students()->attach($student->id, ['role' => 'Member', 'joined_at' => now()]);
            $students[] = $student;
        }
        $this->makeSubmission($students[1], $problem, $activity, ['source' => 'Assignments', 'score' => 6, 'evaluated_score' => null]);
        $url = "/api/assignments/{$activity->id}/submissions";

        $first = $this->getJson("{$url}?per_page=2")->assertOk()->json();
        $this->assertSame(['Lê Bình', 'Đỗ An'], array_column($first['data'], 'student'));
        $this->assertSame([3, 1, 2], [$first['total'], $first['page'], $first['perPage']]);
        $this->assertEquals(['rows' => 3, 'submitted' => 1, 'unsubmitted' => 2, 'average' => 6], $first['stats']);
        $this->assertFalse($first['multipleProblems']);
        $this->assertSame(['1'], $first['variants']);
        $this->assertCount(1, $first['classes']);

        $this->assertSame(['Võ Cường'], array_column($this->getJson("{$url}?per_page=2&page=9")->json('data'), 'student'));
        $this->assertSame(['Đỗ An'], array_column($this->getJson("{$url}?search=" . urlencode('đỗ'))->json('data'), 'student'));
        $filtered = $this->getJson("{$url}?status=" . urlencode('Not submitted'))->json();
        $this->assertSame(2, $filtered['total']);
        $this->assertSame(3, $filtered['stats']['rows']);
        $this->assertSame(0, $this->getJson("{$url}?class=khong-co")->json('total'));
    }
}
