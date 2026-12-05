<?php

declare(strict_types=1);

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\DemoAttendance;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Circulars\Actions\AcknowledgeCircular;
use Modules\Circulars\Actions\PublishCircular;
use Modules\Circulars\Enums\CircularScope;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Custody\Actions\CreateRoom;
use Modules\Custody\Actions\RegisterRoomContents;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\RecordOpeningBalance;
use Modules\Leave\Actions\RunYearlyGrant;
use Modules\Leave\Actions\SubmitLeaveRequest;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveSpec;
use Modules\Letters\Actions\DraftThankYouLetter;
use Modules\Letters\Actions\IssueThankYouLetter;
use Modules\Letters\Actions\Warnings\CreateWarning;
use Modules\Letters\Actions\Warnings\InformWarning;
use Modules\Letters\Actions\Warnings\ProposeWarningLevel;
use Modules\Letters\Enums\WarningLevel;
use Modules\Memos\Actions\SubmitMemo;
use Modules\Memos\Enums\MemoType;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use Modules\Performance\Actions\AcknowledgeEvaluation;
use Modules\Performance\Actions\AddEvaluation;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Requests\Actions\SubmitAdministrativeNeed;
use Modules\Requests\Actions\SubmitFaultReport;
use Modules\Store\Actions\CreateStoreItem;
use Modules\Store\Actions\SubmitItemRequest;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\HandoverService;
use Modules\Training\Actions\ApproveTraining;
use Modules\Training\Actions\SubmitTraining;
use Modules\Workflow\Actions\ApproveApprovalStep;
use Modules\Workflow\Actions\RejectApprovalStep;
use Modules\Workflow\Models\ApprovalInstance;
use RuntimeException;
use Throwable;

/**
 * Demo data for trying every screen: six departments with heads, ~40 employees with contracts and balances, three
 * months of attendance, leave (past, pending, rejected), evaluations, warnings, thank-you letters, circulars, memos,
 * administrative needs, trainings, the store with custody and rooms, item requests, fault reports and two complaints.
 * Everything goes through the real actions (approval chains, balances, audit). It ADDS to an existing database and
 * runs once: a second run stops at the marker department `DM-FIN`.
 *
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * Demo accounts (password DEMO_PASSWORD, local test data only): hr@demo.test (HR), deputy@demo.test (Deputy CEO),
 * head@demo.test (head of Finance), employee@demo.test (Finance), store@demo.test (storekeeper). Every other demo
 * employee has an account with a temporary password, as a real one would.
 */
final class DemoDataSeeder extends Seeder
{
    public const string DEMO_PASSWORD = 'Demo@2026!';

    private const string MARKER = 'DM-FIN';

    private CarbonImmutable $today;

    private CarbonImmutable $from;

    /** @var array<string, Department> code => department */
    private array $departments = [];

    /** @var list<Employee> */
    private array $employees = [];

    /** @var array<string, User> demo key => account */
    private array $accounts = [];

    /** @var array<string, StoreItem> */
    private array $items = [];

    /** @var array<string, int> */
    private array $made = [];

    /** @var list<string> */
    private array $failures = [];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoDataSeeder creates demo accounts with default passwords and never runs in production.');
        }

        if (Department::query()->where('code', self::MARKER)->exists()) {
            $this->console()->warn('Demo data is already there (department '.self::MARKER.'). Nothing to do.');

            return;
        }

        mt_srand(2026); // the same demo every time
        $this->today = CarbonImmutable::today();
        $this->from = $this->today->subMonthsNoOverflow(3)->startOfMonth();

        $bootstrap = User::query()->where('is_active', true)->role('hr')->whereNotNull('employee_id')->first();

        if (! $bootstrap instanceof User) {
            $this->console()->error('An active HR account with an employee record is needed to create the demo employees.');

            return;
        }

        $this->section('schedule', fn () => $this->extendCompanySchedule());
        $this->section('organization', fn () => $this->organization());
        $this->section('employees', fn () => $this->createEmployees($bootstrap));

        if ($this->employees === []) {
            $this->report();

            return;
        }

        $this->section('balances', fn () => $this->balances());
        $this->section('leave', fn () => $this->leave());
        $this->section('attendance', fn () => $this->attendance());
        $this->section('evaluations', fn () => $this->evaluations());
        $this->section('warnings', fn () => $this->warnings());
        $this->section('thank_you', fn () => $this->thankYou());
        $this->section('circulars', fn () => $this->circulars());
        $this->section('memos', fn () => $this->memos());
        $this->section('needs', fn () => $this->needs());
        $this->section('trainings', fn () => $this->trainings());
        $this->section('store', fn () => $this->store());
        $this->section('custody', fn () => $this->custody());
        $this->section('rooms', fn () => $this->rooms());
        $this->section('item_requests', fn () => $this->itemRequests());
        $this->section('fault_reports', fn () => $this->faultReports());
        $this->section('complaints', fn () => $this->complaints());
        $this->section('renewals', fn () => $this->renewals());

        Auth::forgetUser();
        $this->report();
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Organization and people
    // -----------------------------------------------------------------------------------------------------------------

    /** Attendance needs a schedule over the whole demo period: the company schedule starts at its beginning. */
    private function extendCompanySchedule(): void
    {
        DB::table('schedule_assignments')
            ->where('scope', 'company')->whereNull('effective_to')
            ->where('effective_from', '>', $this->from->toDateString())
            ->update(['effective_from' => $this->from->toDateString(), 'updated_at' => now()]);

        foreach (DB::table('schedule_assignments')->where('scope', 'company')->pluck('work_schedule_id') as $schedule) {
            $first = DB::table('work_schedule_versions')->where('work_schedule_id', $schedule)->orderBy('effective_from')->first();

            if ($first !== null && $first->effective_from > $this->from->toDateString()) {
                DB::table('work_schedule_versions')->where('id', $first->id)->update(['effective_from' => $this->from->toDateString(), 'updated_at' => now()]);
            }
        }
    }

    private function organization(): void
    {
        foreach ([
            ['DM-FIN', 'المالية', 'Finance'],
            ['DM-SAL', 'المبيعات', 'Sales'],
            ['DM-OPS', 'العمليات', 'Operations'],
            ['DM-CS', 'خدمة العملاء', 'Customer Service'],
            ['DM-IT', 'تقنية المعلومات', 'Information Technology'],
            ['DM-PRC', 'المشتريات والمخازن', 'Procurement & Stores'],
            ['DM-HRS', 'شؤون الموظفين', 'Personnel Affairs'],
        ] as [$code, $ar, $en]) {
            $this->departments[$code] = Department::query()->create(['code' => $code, 'name_ar' => $ar, 'name_en' => $en, 'is_active' => true]);
            $this->count('departments');
        }
    }

    private function jobTitle(string $ar, string $en): JobTitle
    {
        return JobTitle::query()->firstOrCreate(['name_ar' => $ar], ['name_en' => $en, 'is_active' => true]);
    }

    private function createEmployees(User $bootstrap): void
    {
        $titles = [
            'head' => $this->jobTitle('رئيس قسم', 'Head of Department'),
            'accountant' => $this->jobTitle('محاسب', 'Accountant'),
            'sales' => $this->jobTitle('مندوب مبيعات', 'Sales Representative'),
            'ops' => $this->jobTitle('منسق عمليات', 'Operations Coordinator'),
            'cs' => $this->jobTitle('موظف خدمة عملاء', 'Customer Service Agent'),
            'it' => $this->jobTitle('مهندس شبكات', 'Network Engineer'),
            'dev' => $this->jobTitle('مطور برمجيات', 'Software Developer'),
            'store' => $this->jobTitle('أمين مخزن', 'Storekeeper'),
            'buyer' => $this->jobTitle('موظف مشتريات', 'Procurement Officer'),
            'hr' => $this->jobTitle('أخصائي موارد بشرية', 'HR Specialist'),
            'deputy' => $this->jobTitle('معاون المدير التنفيذي', 'Deputy CEO'),
        ];
        $roleTitle = ['DM-FIN' => 'accountant', 'DM-SAL' => 'sales', 'DM-OPS' => 'ops', 'DM-CS' => 'cs', 'DM-IT' => 'it', 'DM-PRC' => 'buyer'];

        $first = ['أحمد', 'محمد', 'علي', 'حسين', 'حسن', 'مصطفى', 'عمر', 'زيد', 'كرار', 'مرتضى', 'يوسف', 'إبراهيم', 'سجاد', 'حيدر', 'عباس', 'ياسر', 'منتظر', 'أيمن', 'فاطمة', 'زينب', 'مريم', 'نور', 'سارة', 'رقية', 'هدى', 'آية', 'دعاء', 'رسل', 'شهد', 'تبارك', 'ملاك', 'زهراء', 'بنين', 'غدير', 'إسراء', 'ريام', 'دانية', 'لمى', 'جنان', 'سرى'];
        $last = ['الجبوري', 'العبيدي', 'الساعدي', 'الربيعي', 'الخفاجي', 'الموسوي', 'الحسيني', 'التميمي', 'الزبيدي', 'الشمري', 'الدليمي', 'العزاوي', 'الكعبي', 'البياتي', 'الطائي'];
        $female = 18; // names from index 18 on are female

        $hr = $this->departments['DM-FIN'] ?? null;
        // The demo HR gets a department of its own: the existing HR head may not place people in their own department.
        $hrDepartment = $this->departments['DM-HRS'] ?? $hr;
        $topDepartment = Department::query()->where('code', 'BOD')->first() ?? $hr;

        // Who is created, in order: [key, department, title, demo account?, role]
        $plan = [['hr', $hrDepartment, $titles['hr'], 'hr@demo.test', 'hr'], ['deputy', $topDepartment, $titles['deputy'], 'deputy@demo.test', 'deputy_ceo']];

        foreach (array_diff(array_keys($this->departments), ['DM-HRS']) as $code) {
            $plan[] = ['head:'.$code, $this->departments[$code], $titles['head'], $code === 'DM-FIN' ? 'head@demo.test' : null, null];
            $size = $code === 'DM-PRC' ? 4 : 6;

            for ($i = 0; $i < $size; $i++) {
                $title = $code === 'DM-IT' && $i % 2 === 1 ? $titles['dev'] : $titles[$roleTitle[$code]];
                $account = match (true) {
                    $code === 'DM-FIN' && $i === 0 => 'employee@demo.test',
                    $code === 'DM-PRC' && $i === 0 => 'store@demo.test',
                    default => null,
                };
                $plan[] = ['emp:'.$code.':'.$i, $this->departments[$code], $code === 'DM-PRC' && $i === 0 ? $titles['store'] : $title, $account, $code === 'DM-PRC' && $i === 0 ? 'storekeeper' : null];
            }
        }

        Auth::setUser($bootstrap);
        $types = ['permanent', 'permanent', 'permanent', 'fixed_term', 'fixed_term', 'part_time', 'trainee'];
        $n = 0;

        foreach ($plan as [$key, $department, $title, $email, $role]) {
            if (! $department instanceof Department) {
                continue;
            }

            $index = $n % count($first);
            $isFemale = $index >= $female;
            $name = $first[$index].' '.$first[($index * 7 + 3) % $female].' '.$last[$n % count($last)];
            $type = str_starts_with($key, 'head') || in_array($key, ['hr', 'deputy'], true) ? 'permanent' : $types[$n % count($types)];
            $hired = $this->today->subMonths(mt_rand(5, 40))->startOfMonth()->addDays(mt_rand(0, 20));
            $ends = match ($type) {
                // A few contracts end within the month (contract renewals), the rest next year.
                'fixed_term' => $n % 3 === 0 ? $this->today->addDays(mt_rand(10, 28)) : $this->today->addMonths(mt_rand(4, 14)),
                'trainee' => $this->today->addMonths(2),
                default => null,
            };

            $result = app(CreateEmployee::class)->handle([
                'full_name_ar' => $name,
                'full_name_en' => null,
                'gender' => $isFemale ? 'female' : 'male',
                'date_of_birth' => $this->today->subYears(mt_rand(23, 52))->subDays(mt_rand(0, 360))->toDateString(),
                'phone' => '0770'.str_pad((string) mt_rand(0, 9999999), 7, '0', STR_PAD_LEFT),
                'email' => $email ?? sprintf('demo%02d@demo.test', $n + 1),
                'address' => 'بغداد',
                'fingerprint_id' => (string) (9000 + $n),
                'department_id' => $department->id,
                'job_title_id' => $title->id,
                'hire_date' => $hired->toDateString(),
                'employment_type' => $type,
                'contract' => [
                    'type' => $type,
                    'starts_on' => $hired->toDateString(),
                    'ends_on' => $ends?->toDateString(),
                    'salary' => (string) (str_starts_with($key, 'head') ? mt_rand(18, 26) * 100000 : mt_rand(8, 15) * 100000),
                    'notes' => null,
                ],
            ]);

            $employee = $result['employee'];
            $user = $result['user'];
            $this->employees[] = $employee;
            $this->count('employees');

            if ($email !== null) {
                $user->forceFill(['password' => Hash::make(self::DEMO_PASSWORD), 'must_change_password' => false])->save();

                if ($role !== null) {
                    $user->assignRole($role);
                }

                $this->accounts[$email] = $user;
            }

            if (str_starts_with($key, 'head:')) {
                $department->forceFill(['manager_employee_id' => $employee->id])->save();
            }

            if ($key === 'hr') {
                Auth::setUser($user); // everything after is done by the demo HR
            }

            $n++;
        }

        // Accounts whose employee data were cached before the role and heads were set.
        foreach ($this->accounts as $user) {
            $user->refresh();
        }
    }

    private function hr(): User
    {
        return $this->accounts['hr@demo.test'];
    }

    private function userOf(Employee $employee): ?User
    {
        return User::query()->where('employee_id', $employee->id)->where('is_active', true)->first();
    }

    /** @return list<Employee> the demo employees who are not department heads, HR or the Deputy */
    private function staff(): array
    {
        $heads = Department::query()->whereNotNull('manager_employee_id')->pluck('manager_employee_id')->all();
        $special = array_filter([$this->accounts['hr@demo.test']->employee_id ?? null, $this->accounts['deputy@demo.test']->employee_id ?? null]);

        return array_values(array_filter($this->employees, fn (Employee $e): bool => ! in_array($e->id, [...$heads, ...$special], true)));
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Leave and attendance
    // -----------------------------------------------------------------------------------------------------------------

    private function balances(): void
    {
        app(RunYearlyGrant::class)->handle($this->today);
        $annual = LeaveType::query()->where('code', 'annual')->first();

        if ($annual instanceof LeaveType) {
            foreach ($this->employees as $employee) {
                app(RecordOpeningBalance::class)->handle($employee, $annual, (float) mt_rand(8, 30), $this->from, $this->hr()->id);
                $this->count('opening balances');
            }
        }
    }

    private function leave(): void
    {
        $annual = LeaveType::query()->where('code', 'annual')->firstOrFail();
        $sick = LeaveType::query()->where('code', 'sick')->first();
        $hourly = LeaveType::query()->where('code', 'hourly')->first();
        $staff = array_values(array_filter($this->staff(), fn (Employee $e): bool => $e->employment_type->value !== 'trainee'));

        // Past leave, recorded by HR as approved.
        foreach (array_slice($staff, 0, 18) as $i => $employee) {
            $start = $this->workingDay($this->from->addDays(mt_rand(5, 70)));
            $type = $i % 4 === 3 && $sick instanceof LeaveType ? $sick : $annual;
            $this->attempt('past leave', fn () => app(SubmitLeaveRequest::class)->handle(
                $this->hr(), $employee, $type, new LeaveSpec($start, $start->addDays(mt_rand(0, 2))), 'إجازة', [], true,
            ));
        }

        // Requests submitted by the employees themselves: they go to their head, then HR.
        foreach (array_slice($staff, 18, 9) as $i => $employee) {
            $user = $this->userOf($employee);

            if (! $user instanceof User) {
                continue;
            }

            $start = $this->workingDay($this->today->addDays(mt_rand(3, 25)));
            // Hourly leave is asked for the same day only.
            $isHourly = $i % 3 === 2 && $hourly instanceof LeaveType && isset($this->scheduleDays()[$this->today->dayOfWeek]);
            $start = $isHourly ? $this->today : $start;
            $request = $this->attempt('pending leave', fn () => app(SubmitLeaveRequest::class)->handle(
                $user, $employee, $isHourly ? $hourly : $annual,
                $isHourly ? new LeaveSpec($start, null, '09:00', '11:00') : new LeaveSpec($start, $start->addDays(mt_rand(0, 3))),
                $isHourly ? 'مراجعة دائرة رسمية' : 'ظرف عائلي', [],
            ));

            if ($request instanceof LeaveRequest) {
                match ($i % 4) {
                    0 => $this->decide($request, approve: true),  // the head approved; waits for HR
                    1 => $this->decide($request, approve: false), // rejected by the head
                    default => null,                              // still with the head
                };
            }
        }
    }

    private function decide(Model $subject, bool $approve): void
    {
        $instance = ApprovalInstance::query()->where('subject_id', $subject->getKey())->first();
        $step = $instance?->currentStep();

        if ($step === null) {
            return;
        }

        $approver = $step->assigned_employee_id !== null
            ? User::query()->where('employee_id', $step->assigned_employee_id)->first()
            : $this->hr();

        if (! $approver instanceof User) {
            return;
        }

        $this->attempt('approval decision', fn () => $approve
            ? app(ApproveApprovalStep::class)->handle($step, $approver, null)
            : app(RejectApprovalStep::class)->handle($step, $approver, 'التوقيت غير مناسب لضغط العمل'));
    }

    private function workingDay(CarbonImmutable $day): CarbonImmutable
    {
        $days = $this->scheduleDays();

        while (! isset($days[$day->dayOfWeek])) {
            $day = $day->addDay();
        }

        return $day;
    }

    /** @return array<int, array{0: string, 1: string}> weekday (0 = Sunday) => [starts_at, ends_at] of the company schedule */
    private function scheduleDays(): array
    {
        return app(DemoAttendance::class)->scheduleDays();
    }

    /** Device punches over the demo period (some late, a few absent), then the days are calculated as usual. */
    private function attendance(): void
    {
        $result = app(DemoAttendance::class)->fill($this->from, $this->today);
        $this->made['punches'] = $result['punches'];
        $this->made['attendance days'] = $result['days'];
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Performance and letters
    // -----------------------------------------------------------------------------------------------------------------

    private function evaluations(): void
    {
        $months = [$this->today->subMonthsNoOverflow(3), $this->today->subMonthsNoOverflow(2), $this->today->subMonthsNoOverflow(1)];
        $staff = $this->staff();

        foreach ($months as $m => $month) {
            foreach ($staff as $i => $employee) {
                if (CarbonImmutable::parse($employee->hire_date)->gt($month->startOfMonth())) {
                    continue;
                }

                $form = $this->attempt('evaluation', fn () => app(AddEvaluation::class)->handle($this->hr(), $employee, $month->year, $month->month));

                if (! $form instanceof EmployeeEvaluation) {
                    continue;
                }

                $evaluator = $form->evaluator_employee_id !== null ? User::query()->where('employee_id', $form->evaluator_employee_id)->first() : $this->hr();

                if (! $evaluator instanceof User) {
                    continue;
                }

                // A steady level per person: a few weak performers so the performance flags have something to show.
                $base = match (true) {
                    $i % 9 === 4 => 5,
                    $i % 5 === 0 => 9,
                    default => 7,
                };
                $grades = [];

                foreach ($form->cycle->criteria_snapshot ?? [] as $criterion) {
                    $grades[$criterion['id']] = Grade::from(max(1, min(10, $base + mt_rand(-1, 1))));
                }

                $this->attempt('evaluation scores', fn () => app(SaveEvaluationScores::class)->handle($form, $evaluator, $grades));

                // The latest month: some forms stay drafts with the evaluator.
                if ($m === 2 && $i % 4 === 0) {
                    $this->count('evaluation drafts');

                    continue;
                }

                $submitted = $this->attempt('evaluation submit', fn () => app(SubmitEvaluation::class)->handle($form->refresh(), $evaluator));
                $own = $this->userOf($employee);

                if ($submitted instanceof EmployeeEvaluation && $own instanceof User && $m < 2) {
                    if ($i % 11 === 3) {
                        $this->attempt('evaluation objection', fn () => app(CommentOnEvaluation::class)->handle($submitted, $own, 'أرى أن درجة الالتزام لا تعكس دوامي الفعلي.', true));
                    } else {
                        $this->attempt('evaluation acknowledged', fn () => app(AcknowledgeEvaluation::class)->handle($submitted, $own));
                    }
                }
            }
        }
    }

    private function warnings(): void
    {
        foreach (array_slice($this->staff(), 2, 4) as $i => $employee) {
            // The case is opened (and recorded: HR's own case) three weeks ago, so the employee's response window is over.
            CarbonImmutable::setTestNow($this->today->subDays(21 - $i)->setTime(10, 0));
            Carbon::setTestNow(CarbonImmutable::getTestNow());

            try {
                $warning = $this->attempt('warning', fn () => app(CreateWarning::class)->handle(
                    $this->hr(), $employee->id, $this->today->subDays(25 - $i)->toDateString(), 'تأخر متكرر عن الدوام دون عذر خلال الشهر.', [],
                ));
            } finally {
                CarbonImmutable::setTestNow();
                Carbon::setTestNow();
            }

            if ($warning === null || $i === 3) {
                continue; // the last one waits for HR's decision
            }

            $level = match ($i) {
                0 => WarningLevel::Note,
                1 => WarningLevel::Warning,
                default => WarningLevel::FinalWarning,
            };
            $issued = $this->attempt('warning issued', fn () => app(ProposeWarningLevel::class)->handle($warning, $this->hr(), $level, 'نلفت انتباهكم إلى ضرورة الالتزام بأوقات الدوام الرسمي.'));

            if ($issued !== null && $i < 2) {
                $this->attempt('warning informed', fn () => app(InformWarning::class)->handle($issued, $this->hr()));
            }
        }
    }

    private function thankYou(): void
    {
        $ceo = User::query()->where('is_active', true)->role('ceo')->first();

        foreach (array_slice($this->staff(), 6, 4) as $i => $employee) {
            $letter = $this->attempt('thank-you draft', fn () => app(DraftThankYouLetter::class)->handle(
                $this->hr(), $employee->id, 'شكر وتقدير', 'لجهوده المتميزة في إنجاز مهام القسم ضمن الوقت المحدد.',
            ));

            if ($letter !== null && $ceo instanceof User && $i < 3) {
                $this->attempt('thank-you issued', fn () => app(IssueThankYouLetter::class)->handle($letter, $ceo));
            }
        }
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Communication and requests
    // -----------------------------------------------------------------------------------------------------------------

    private function circulars(): void
    {
        $publish = app(PublishCircular::class);
        $made = [
            $this->attempt('circular', fn () => $publish->handle($this->hr(), CircularScope::AllEmployees, null, [], true, 'تحديث أوقات الدوام الرسمي', "يبدأ الدوام الرسمي من الساعة الثامنة صباحًا.\nيرجى الالتزام بالبصمة عند الدخول والخروج.", [])),
            $this->attempt('circular', fn () => $publish->handle($this->hr(), CircularScope::DepartmentHeads, null, [], true, 'تسليم تقييمات الشهر', 'يرجى من رؤساء الأقسام إكمال تقييمات الموظفين قبل نهاية الأسبوع.', [])),
            $this->attempt('circular', fn () => $publish->handle($this->hr(), CircularScope::AllEmployees, null, [], false, 'عطلة رسمية', 'تعطل الدوائر الرسمية بمناسبة العطلة الرسمية القادمة.', [])),
        ];
        $head = Department::query()->where('code', 'DM-FIN')->first()?->manager_employee_id;
        $headUser = $head !== null ? User::query()->where('employee_id', $head)->first() : null;

        if ($headUser instanceof User) {
            $made[] = $this->attempt('circular', fn () => $publish->handle($headUser, CircularScope::Department, $this->departments['DM-FIN'], [], true, 'اجتماع القسم الأسبوعي', 'اجتماع القسم يوم الأحد الساعة العاشرة صباحًا.', []));
        }

        // About half the recipients have read and acknowledged them.
        foreach (array_filter($made) as $circular) {
            foreach ($circular->recipients()->get() as $k => $recipient) {
                $user = $k % 2 === 0 ? User::query()->where('employee_id', $recipient->employee_id)->where('is_active', true)->first() : null;

                if ($user instanceof User) {
                    $this->attempt('circular acknowledged', fn () => app(AcknowledgeCircular::class)->handle($circular, $user), quiet: true);
                }
            }
        }
    }

    private function memos(): void
    {
        foreach (array_slice($this->staff(), 10, 4) as $i => $employee) {
            $user = $this->userOf($employee);

            if ($user instanceof User) {
                $this->attempt('memo', fn () => app(SubmitMemo::class)->handle(
                    $user, $employee, MemoType::Problem,
                    ['عطل في جهاز البصمة', 'نقص في المستلزمات المكتبية', 'تكييف الغرفة لا يعمل', 'طلب تغيير موقع المكتب'][$i],
                    'نرجو متابعة الموضوع ومعالجته في أقرب وقت.',
                    ['leave_type_id' => null, 'starts_on' => null, 'ends_on' => null, 'starts_at' => null, 'ends_at' => null], [],
                ));
            }
        }
    }

    private function needs(): void
    {
        foreach (array_slice($this->staff(), 14, 4) as $i => $employee) {
            $user = $this->userOf($employee);

            if ($user instanceof User) {
                $need = $this->attempt('administrative need', fn () => app(SubmitAdministrativeNeed::class)->handle(
                    $user, $employee, ['تأييد استمرار بالخدمة', 'كتاب عدم ممانعة', 'تأييد راتب', 'نسخة من العقد'][$i], 'لغرض تقديمه إلى جهة رسمية.', null,
                ));

                if ($need !== null && $i < 2) {
                    $this->decide($need, approve: true);
                }
            }
        }
    }

    private function trainings(): void
    {
        foreach (array_slice($this->staff(), 4, 5) as $i => $employee) {
            $start = $this->today->subDays(40 - $i * 7);
            $training = $this->attempt('training', fn () => app(SubmitTraining::class)->handle($this->hr(), $employee->id, [
                'course_name' => ['إدارة الوقت', 'مهارات التواصل', 'أساسيات Excel', 'خدمة العملاء المتميزة', 'السلامة المهنية'][$i],
                'provider' => 'مركز التطوير المهني',
                'starts_on' => $start->toDateString(),
                'ends_on' => $start->addDays(2)->toDateString(),
                'hours' => '12',
            ], null));

            if ($training !== null && $i < 3) {
                $this->attempt('training approved', fn () => app(ApproveTraining::class)->handle($training, $this->hr()));
            }
        }
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Store, custody and rooms
    // -----------------------------------------------------------------------------------------------------------------

    private function store(): void
    {
        $storekeeper = $this->accounts['store@demo.test'] ?? $this->hr();
        $category = fn (string $ar): StoreCategory => StoreCategory::query()->firstOrCreate(['name_ar' => $ar], ['is_active' => true]);
        $catalog = [
            ['laptop', 'لابتوب Dell Latitude', 'لابتوب', 'returnable', 'piece', '12', '3'],
            ['monitor', 'شاشة 24 بوصة', 'أجهزة إلكترونية', 'returnable', 'piece', '15', '4'],
            ['printer', 'طابعة ليزرية', 'أجهزة إلكترونية', 'returnable', 'piece', '4', '1'],
            ['phone', 'هاتف مكتبي', 'أجهزة إلكترونية', 'returnable', 'piece', '10', '2'],
            ['chair', 'كرسي مكتب', 'أثاث', 'returnable', 'piece', '20', '5'],
            ['desk', 'مكتب خشبي', 'أثاث', 'returnable', 'piece', '8', '2'],
            ['cabinet', 'خزانة ملفات', 'أثاث', 'returnable', 'piece', '6', '1'],
            ['ac', 'مكيف سبليت', 'أجهزة إلكترونية', 'returnable', 'piece', '3', '1'],
            ['paper', 'ورق A4', 'قرطاسية', 'consumable', 'ream', '40', '50'],
            ['pens', 'أقلام جاف', 'قرطاسية', 'consumable', 'box', '25', '10'],
            ['toner', 'حبر طابعة', 'قرطاسية', 'consumable', 'piece', '2', '5'],
            ['files', 'ملفات حفظ', 'قرطاسية', 'consumable', 'pack', '18', '10'],
            ['cleaner', 'معقم أسطح', 'مستلزمات تنظيف', 'consumable', 'litre', '3', '10'],
            ['tissue', 'مناديل ورقية', 'مستلزمات تنظيف', 'consumable', 'box', '30', '20'],
        ];

        foreach ($catalog as [$key, $name, $cat, $kind, $unit, $quantity, $min]) {
            $this->items[$key] = app(CreateStoreItem::class)->handle([
                'category_id' => $category($cat)->id, 'name_ar' => $name, 'unit' => $unit, 'kind' => $kind,
                'track_serials' => false, 'min_stock' => $min, 'is_active' => true,
            ], $quantity, [], $storekeeper);
            $this->count('store items');
        }
    }

    private function custody(): void
    {
        $storekeeper = $this->accounts['store@demo.test'] ?? $this->hr();
        $handovers = app(HandoverService::class);

        foreach (array_slice($this->staff(), 0, 12) as $i => $employee) {
            $lines = [['item_id' => $this->items['laptop']->id, 'quantity' => '1']];

            if ($i % 2 === 0) {
                $lines[] = ['item_id' => $this->items['monitor']->id, 'quantity' => '1'];
            }

            $this->attempt('custody handover', fn () => $handovers->direct(RecipientType::Employee, $employee->id, $employee->id, $lines, $storekeeper, 'تسليم عهدة عمل', null));
        }
    }

    private function rooms(): void
    {
        foreach (['DM-FIN' => 'غرفة المحاسبة', 'DM-IT' => 'غرفة الخوادم', 'DM-CS' => 'صالة خدمة العملاء'] as $code => $name) {
            $department = $this->departments[$code] ?? null;

            if (! $department instanceof Department) {
                continue;
            }

            $members = Employee::query()->where('department_id', $department->id)->limit(3)->pluck('id')->all();
            $room = $this->attempt('room', fn () => app(CreateRoom::class)->handle(['department_id' => $department->id, 'name_ar' => $name, 'general' => false, 'member_ids' => $members]));

            if ($room !== null) {
                $this->attempt('room contents', fn () => app(RegisterRoomContents::class)->handle($room, [
                    ['item_id' => $this->items['desk']->id, 'item_name' => null, 'quantity' => '4', 'condition' => CustodyCondition::Used, 'serial' => null, 'notes' => null],
                    ['item_id' => $this->items['chair']->id, 'item_name' => null, 'quantity' => '6', 'condition' => CustodyCondition::Used, 'serial' => null, 'notes' => null],
                    ['item_id' => $this->items['ac']->id, 'item_name' => null, 'quantity' => '1', 'condition' => CustodyCondition::New, 'serial' => null, 'notes' => null],
                    ['item_id' => $this->items['cabinet']->id, 'item_name' => null, 'quantity' => '2', 'condition' => CustodyCondition::Damaged, 'serial' => null, 'notes' => 'باب مكسور'],
                ], $this->hr()));
            }
        }
    }

    private function itemRequests(): void
    {
        foreach (array_slice($this->staff(), 20, 4) as $i => $employee) {
            $user = $this->userOf($employee);

            if ($user instanceof User) {
                $this->attempt('item request', fn () => app(SubmitItemRequest::class)->handle($user, $employee, null, [
                    ['item_id' => $this->items[['paper', 'pens', 'files', 'toner'][$i]]->id, 'quantity' => '2'],
                ], 'لاحتياجات العمل اليومي'));
            }
        }
    }

    private function faultReports(): void
    {
        foreach (array_slice($this->staff(), 24, 3) as $i => $employee) {
            $user = $this->userOf($employee);

            if ($user instanceof User) {
                $this->attempt('fault report', fn () => app(SubmitFaultReport::class)->handle($user, $employee, [
                    'item_text' => ['طابعة الطابق الثاني', 'مكيف غرفة الاجتماعات', 'إنارة الممر'][$i],
                    'location' => 'المبنى الرئيسي',
                    'description' => 'لا يعمل بشكل صحيح منذ يومين.',
                    'custody_record_id' => null,
                ], null));
            }
        }
    }

    private function complaints(): void
    {
        $staff = $this->staff();

        foreach ([[1, 7, 'تعامل غير لائق في العمل'], [9, 15, 'توزيع غير عادل للمهام']] as [$from, $against, $subject]) {
            $complainant = isset($staff[$from]) ? $this->userOf($staff[$from]) : null;

            if ($complainant instanceof User && isset($staff[$against])) {
                $this->attempt('complaint', fn () => app(FileComplaint::class)->handle(
                    $complainant, ComplaintLevel::Normal, [['type' => ComplaintPartyType::Employee, 'id' => $staff[$against]->id]], $subject, 'تكرر الموقف أكثر من مرة خلال الشهر الماضي.',
                ));
            }
        }
    }

    private function renewals(): void
    {
        $result = app(ProcessContractRenewals::class)->handle($this->today);
        $this->made['renewal run'] = count($result);
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------------------------------------------------

    private function section(string $name, Closure $work): void
    {
        $this->console()->getOutput()->write("  {$name} … ");

        try {
            $work();
            $this->console()->getOutput()->writeln('<info>done</info>');
        } catch (Throwable $e) {
            $this->failures[] = "{$name}: ".$e->getMessage();
            $this->console()->getOutput()->writeln('<error>failed</error> '.$e->getMessage());
        }
    }

    /** One record: a refusal (a business rule) is counted and skipped, never stops the section. */
    private function attempt(string $what, Closure $work, bool $quiet = false): mixed
    {
        try {
            $result = $work();
            $this->count($what);

            return $result;
        } catch (Throwable $e) {
            if (! $quiet) {
                $this->failures[] = "{$what}: ".Str::limit($e->getMessage(), 160);
            }

            return null;
        }
    }

    private function console(): Command
    {
        return $this->command ?? throw new RuntimeException('Run this seeder from artisan (db:seed).');
    }

    private function count(string $what): void
    {
        $this->made[$what] = ($this->made[$what] ?? 0) + 1;
    }

    private function report(): void
    {
        $this->console()->newLine();
        $this->console()->table(['Created', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($this->made), $this->made));

        if ($this->failures !== []) {
            $grouped = array_count_values($this->failures);
            $this->console()->warn('Skipped ('.count($this->failures).'):');

            foreach (array_slice($grouped, 0, 25, true) as $message => $times) {
                $this->console()->line("  {$times}× {$message}");
            }
        }

        $this->console()->info('Demo accounts (password '.self::DEMO_PASSWORD.'): '.implode(', ', array_keys($this->accounts)));
    }
}
