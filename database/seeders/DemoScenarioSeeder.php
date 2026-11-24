<?php

declare(strict_types=1);

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Concerns\RefusesProduction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Attendance\Actions\SubmitFingerprintCorrection;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Calendar\Models\Holiday;
use Modules\Complaints\Actions\CloseComplaint;
use Modules\Complaints\Actions\FileComplaint;
use Modules\Complaints\Actions\TakeComplaint;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Contracts\Actions\ProcessContractRenewals;
use Modules\Contracts\Actions\RecommendRenewal;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Correspondence\Actions\AddCorrespondenceComment;
use Modules\Correspondence\Actions\AssignCorrespondence;
use Modules\Correspondence\Actions\ChangeCorrespondenceStatus;
use Modules\Correspondence\Actions\RegisterCorrespondence;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Custody\Actions\CreateRoom;
use Modules\Custody\Actions\ProcessInventoryCounts;
use Modules\Custody\Actions\RegisterRoomContents;
use Modules\Custody\Actions\SaveCountSchedule;
use Modules\Custody\Actions\SaveInventoryCountLines;
use Modules\Custody\Actions\SubmitInventoryCount;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\Room;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;
use Modules\DepartmentReports\Actions\SubmitDepartmentReport;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Actions\TerminateEmployee;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Actions\RecordOpeningBalance;
use Modules\Leave\Actions\SubmitLeaveRequest;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Services\LeaveSpec;
use Modules\Letters\Actions\DraftThankYouLetter;
use Modules\Letters\Actions\IssueThankYouLetter;
use Modules\Letters\Actions\Warnings\CreateWarning;
use Modules\Memos\Actions\ChangeIssueStatus;
use Modules\Memos\Actions\SubmitMemo;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Memos\Models\Issue;
use Modules\Memos\Models\Memo;
use Modules\Organization\Models\JobTitle;
use Modules\Performance\Actions\AcknowledgeEvaluation;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Actions\RespondToEvaluation;
use Modules\Performance\Actions\SaveEvaluationScores;
use Modules\Performance\Actions\SubmitEvaluation;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Recruitment\Actions\AddCandidateNote;
use Modules\Recruitment\Actions\ChangeCandidateStage;
use Modules\Recruitment\Actions\ConvertCandidate;
use Modules\Recruitment\Actions\SaveCandidate;
use Modules\Recruitment\Actions\UploadCandidateCv;
use Modules\Recruitment\Enums\CandidateNoteKind;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Enums\RejectionReason;
use Modules\Requests\Actions\ChangeFaultReportStatus;
use Modules\Requests\Actions\SubmitAdministrativeNeed;
use Modules\Requests\Actions\SubmitFaultReport;
use Modules\Requests\Enums\FaultStatus;
use Modules\Store\Actions\ReceiveStock;
use Modules\Store\Actions\SaveStoreCategory;
use Modules\Store\Actions\SaveStoreItem;
use Modules\Store\Actions\SubmitItemRequest;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;
use Modules\Store\Services\HandoverService;
use Modules\Training\Actions\ApproveTraining;
use Modules\Training\Actions\RejectTraining;
use Modules\Training\Actions\SubmitTraining;
use Modules\Workflow\Models\ApprovalInstance;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\ApprovalEngine;
use RuntimeException;

/**
 * LOCAL demo data in every module (never in production), on top of DemoOrganizationSeeder. Everything goes through
 * the REAL actions as the real actor (V29 routing, numbering, custody, audit and notifications as the app produces
 * them); each scenario runs on its own date (Carbon::setTestNow), relative to the day the seed runs.
 */
class DemoScenarioSeeder extends Seeder
{
    use RefusesProduction;

    private CarbonImmutable $today;

    /** @var array<string, StoreItem> */
    private array $items = [];

    public function run(): void
    {
        $key = config('hr.complaints.key');
        $file = config('hr.complaints.key_file');

        if ((! is_string($key) || $key === '') && (! is_string($file) || $file === '')) {
            throw new RuntimeException('HR_COMPLAINTS_KEY is not set: the demo complaints are encrypted with it. Set it in .env, then run again.');
        }

        // Self-sufficient: the reference data it builds on (idempotent seeders), and the demo organization if missing.
        $this->call([DefaultScheduleSeeder::class, LeaveSetupSeeder::class, HrContentSeeder::class]);

        if (User::query()->whereRaw('lower(email) = ?', ['hr@demo.test'])->doesntExist()) {
            $this->call(DemoOrganizationSeeder::class);
        }

        $this->today = CarbonImmutable::now()->startOfDay();

        try {
            $this->scheduleHistory();
            $this->holidays();
            $this->leave();
            $this->attendance();
            $this->requests();
            $this->memos();
            $this->store();
            $this->rooms();
            $this->performance();
            $this->complaints();
            $this->letters();
            $this->training();
            $this->recruitment();
            $this->correspondence();
            $this->clearance();
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            Auth::forgetUser();
        }
    }

    // ---- Calendar --------------------------------------------------------------------------------------------------

    /**
     * The base seed starts the default company schedule today; the demo has history, so the same schedule (its hours
     * version and the company assignment) is dated back to 1 January of last year, as if it had always applied.
     */
    private function scheduleHistory(): void
    {
        $since = $this->today->subYear()->startOfYear()->toDateString();
        DB::table('work_schedule_versions')->update(['effective_from' => $since]);
        DB::table('schedule_assignments')->where('scope', 'company')->update(['effective_from' => $since]);
    }

    private function holidays(): void
    {
        $past = $this->workday($this->today->subDays(40));
        Holiday::query()->create(['name_ar' => 'عطلة رسمية', 'name_en' => 'Public holiday', 'starts_on' => $past, 'ends_on' => $past, 'repeats_yearly' => false]);
        $next = $this->workday($this->today->addDays(20));
        Holiday::query()->create(['name_ar' => 'عيد الوطن', 'name_en' => 'National Day', 'starts_on' => $next, 'ends_on' => $next, 'repeats_yearly' => false]);
    }

    // ---- Leave (V29: manager → HR; a head's own → HR; an HR member's own → another HR member) -------------------------

    private function leave(): void
    {
        $annual = $this->type('annual');
        $sick = $this->type('sick');
        $hourly = $this->type('hourly');
        $hrUser = $this->user('hr.manager@demo.test');
        Auth::setUser($hrUser);

        foreach (Employee::query()->where('status', 'active')->get() as $employee) {
            if ($employee->employment_type->value === 'trainee') {
                continue; // trainees have no annual leave (I2)
            }

            $start = CarbonImmutable::parse($this->today->format('Y').'-01-01')->max($employee->hire_date->toImmutable()->startOfDay());
            $own = $employee->user?->email === 'hr.manager@demo.test';
            $actor = $own ? $this->user('hr@demo.test') : $hrUser;
            app(RecordOpeningBalance::class)->handle($employee, $annual, (float) random_int(6, 14), $start, $actor->id);
        }

        $submit = fn (string $who, LeaveType $type, CarbonImmutable $from, ?CarbonImmutable $to, string $reason, ?UploadedFile $file = null, ?string $startsAt = null, ?string $endsAt = null) => $this->submitLeave($who, $type, $from, $to, $reason, $file, $startsAt, $endsAt);

        // Pending at the manager.
        $this->at($this->today, fn () => $submit('employee2@demo.test', $annual, $this->workday($this->today->addDays(8)), $this->workday($this->today->addDays(9)), 'إجازة عائلية'));
        // Approved by the manager, then HR (taken two weeks ago).
        $past = $this->workday($this->today->subDays(16));
        $leave = $this->at($past->subDays(5), fn () => $submit('employee4@demo.test', $annual, $past, $past, 'مراجعة دائرة حكومية'));
        $this->at($past->subDays(4), fn () => $this->approve($leave, 'it.manager@demo.test'));
        $this->at($past->subDays(3), fn () => $this->approve($leave, 'hr@demo.test', 'موافق'));
        // Rejected by HR.
        $rejected = $this->at($this->today->subDays(3), fn () => $submit('employee6@demo.test', $annual, $this->workday($this->today->addDays(4)), $this->workday($this->today->addDays(6)), 'سفر'));
        $this->at($this->today->subDays(2), fn () => $this->approve($rejected, 'it.manager@demo.test'));
        $this->at($this->today->subDays(1), fn () => $this->reject($rejected, 'hr@demo.test', 'تزامن مع تسليم مشروع مهم'));
        // Sick leave with a medical report, approved.
        $sickDay = $this->workday($this->today->subDays(9));
        $sickLeave = $this->at($sickDay->addDays(1), fn () => $submit('employee1@demo.test', $sick, $sickDay, $this->workday($sickDay->addDay()), 'وعكة صحية', $this->pdf('medical-report.pdf')));
        $this->at($sickDay->addDays(2), fn () => $this->approve($sickLeave, 'support.manager@demo.test'));
        $this->at($sickDay->addDays(3), fn () => $this->approve($sickLeave, 'hr.manager@demo.test'));
        // A head's own request goes straight to HR (V29); an HR member's own goes to another HR member.
        $this->at($this->today, fn () => $submit('it.manager@demo.test', $annual, $this->workday($this->today->addDays(12)), $this->workday($this->today->addDays(13)), 'إجازة سنوية'));
        $this->at($this->today, fn () => $submit('hr@demo.test', $annual, $this->workday($this->today->addDays(15)), null, 'ظرف خاص'));
        // Approved by the head, waiting at HR.
        $waiting = $this->at($this->today->subDays(2), fn () => $submit('maryam.hashimi@demo.test', $annual, $this->workday($this->today->addDays(5)), null, 'إجازة'));
        $this->at($this->today->subDays(1), fn () => $this->approve($waiting, 'ops.manager@demo.test'));
        // Hourly time-off: one approved last week, one pending today.
        $hourDay = $this->workday($this->today->subDays(6));
        $hour = $this->at($hourDay->setTime(8, 30), fn () => $submit('omar.jabouri@demo.test', $hourly, $hourDay, null, 'موعد طبي', null, '10:00', '11:30'));
        $this->at($hourDay->setTime(9, 0), fn () => $this->approve($hour, 'it.manager@demo.test'));
        $this->at($hourDay->setTime(9, 30), fn () => $this->approve($hour, 'hr@demo.test'));
        $todayWork = $this->workday($this->today);
        $this->at($todayWork->setTime(8, 15), fn () => $submit('ali.tamimi@demo.test', $hourly, $todayWork, null, 'إنجاز معاملة', null, '13:00', '14:00'));
    }

    private function submitLeave(string $who, LeaveType $type, CarbonImmutable $from, ?CarbonImmutable $to, string $reason, ?UploadedFile $file, ?string $startsAt, ?string $endsAt): LeaveRequest
    {
        return app(SubmitLeaveRequest::class)->handle($this->user($who), $this->employee($who), $type, new LeaveSpec($from, $to, $startsAt, $endsAt), $reason, $file === null ? [] : [$file]);
    }

    // ---- Attendance: 30 days of punches with lateness, absences, an incomplete day, overtime, corrections -------------

    private function attendance(): void
    {
        $from = $this->today->subDays(30);
        $to = $this->today->subDay();
        $absent = [$this->workday($to->subDays(3))->toDateString() => 'yasser.dulaimi@demo.test', $this->workday($to->subDays(11))->toDateString() => 'employee5@demo.test'];
        $incomplete = [$this->workday($to->subDays(1))->toDateString() => ['employee3@demo.test', 'mustafa.obaidi@demo.test']];
        $late = ['employee4@demo.test', 'ahmed.shammari@demo.test', 'huda.saadi@demo.test'];
        $punches = [];

        foreach (Employee::query()->where('status', 'active')->whereNotNull('fingerprint_id')->with('user')->get() as $employee) {
            $email = (string) $employee->user?->email;

            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                $date = $day->toDateString();

                if ($day->isFriday() || Holiday::query()->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)->exists()
                    || ($absent[$date] ?? null) === $email || $employee->hire_date->gt($day)) {
                    continue;
                }

                $seed = crc32($email.$date);
                $lateDay = in_array($email, $late, true) && $seed % 4 === 0;
                $in = $day->setTime(7, 50 + $seed % 15);
                $in = $lateDay ? $day->setTime(8, 20 + $seed % 25) : $in;
                $out = $day->setTime(16, $seed % 20);
                $out = $seed % 9 === 0 ? $day->setTime(17, 10 + $seed % 30) : $out; // overtime

                $punches[] = ['fingerprint_id' => (string) $employee->fingerprint_id, 'punched_at' => $in];

                if (! in_array($email, $incomplete[$date] ?? [], true)) {
                    $punches[] = ['fingerprint_id' => (string) $employee->fingerprint_id, 'punched_at' => $out];
                }
            }
        }

        $this->at($this->today->setTime(7, 0), function () use ($punches, $from, $to): void {
            app(PunchRecorder::class)->recordFromMachine($punches, PunchSource::Import);
            app(RecalculateAttendance::class)->handle(null, $from, $to);
        });

        // The incomplete day: one correction approved (manager → HR), one still pending.
        $day = $this->workday($to->subDays(1));
        $approved = $this->at($this->today->setTime(9, 0), fn () => app(SubmitFingerprintCorrection::class)
            ->handle($this->user('employee3@demo.test'), $this->employee('employee3@demo.test'), $day, null, '16:05', false, 'نسيت تسجيل الخروج'));
        $this->at($this->today->setTime(10, 0), fn () => $this->approve($approved, 'support.manager@demo.test'));
        $this->at($this->today->setTime(11, 0), fn () => $this->approve($approved, 'hr@demo.test'));
        $this->at($this->today->setTime(9, 15), fn () => app(SubmitFingerprintCorrection::class)
            ->handle($this->user('mustafa.obaidi@demo.test'), $this->employee('mustafa.obaidi@demo.test'), $day, null, '16:10', false, 'عطل في جهاز البصمة'));
    }

    // ---- Administrative needs and fault reports --------------------------------------------------------------------

    private function requests(): void
    {
        $submit = fn (string $who, string $title, string $text) => app(SubmitAdministrativeNeed::class)
            ->handle($this->user($who), $this->employee($who), $title, $text, null);

        $this->at($this->today->subDays(1), fn () => $submit('employee1@demo.test', 'كتاب تأييد استمرار بالخدمة', 'مطلوب لمراجعة المصرف.'));
        $done = $this->at($this->today->subDays(6), fn () => $submit('yasser.dulaimi@demo.test', 'بطاقة دخول جديدة', 'فقدت بطاقة الدخول إلى المبنى.'));
        $this->at($this->today->subDays(5), fn () => $this->approve($done, 'ops.manager@demo.test'));
        $this->at($this->today->subDays(4), fn () => $this->approve($done, 'hr@demo.test', 'صدرت البطاقة وتُستلم من الاستعلامات.'));
        $no = $this->at($this->today->subDays(4), fn () => $submit('huda.saadi@demo.test', 'نقل إلى قسم آخر', 'أرغب بالنقل إلى قسم العمليات.'));
        $this->at($this->today->subDays(3), fn () => $this->reject($no, 'fin.manager@demo.test', 'لا يوجد شاغر حالياً'));

        $fault = fn (string $who, string $item, string $where, string $text) => app(SubmitFaultReport::class)
            ->handle($this->user($who), $this->employee($who), ['item_text' => $item, 'location' => $where, 'description' => $text, 'custody_record_id' => null], null);
        $this->at($this->today->subDays(1), fn () => $fault('employee6@demo.test', 'مكيف الهواء', 'غرفة المطورين', 'المكيف لا يبرّد منذ يومين.'));
        $fixed = $this->at($this->today->subDays(8), fn () => $fault('ahmed.shammari@demo.test', 'باب المرآب', 'المرآب', 'الباب الكهربائي لا يفتح.'));
        $this->at($this->today->subDays(6), fn () => app(ChangeFaultReportStatus::class)->handle($fixed, FaultStatus::Resolved, 'تم إصلاح المحرك.', $this->user('hr.manager@demo.test')));
    }

    // ---- Memos: a leave memo (becomes approved leave) and a problem memo (becomes an issue) ----------------------------

    private function memos(): void
    {
        $annual = $this->type('annual');
        $leaveDay = $this->workday($this->today->addDays(18));
        $leaveMemo = $this->at($this->today->subDays(2), fn () => app(SubmitMemo::class)->handle(
            $this->user('rana.khafaji@demo.test'), $this->employee('rana.khafaji@demo.test'), MemoType::Leave, 'طلب إجازة لظرف عائلي', 'أرجو الموافقة على إجازة ليوم واحد.',
            ['leave_type_id' => $annual->id, 'starts_on' => $leaveDay->toDateString(), 'ends_on' => null, 'starts_at' => null, 'ends_at' => null], [],
        ));
        $this->at($this->today->subDays(1), fn () => $this->approve($leaveMemo, 'fin.manager@demo.test'));
        $this->at($this->today->subDays(1), fn () => $this->approve($leaveMemo, 'hr@demo.test'));

        $problem = $this->at($this->today->subDays(7), fn () => app(SubmitMemo::class)->handle(
            $this->user('employee2@demo.test'), $this->employee('employee2@demo.test'), MemoType::Problem, 'بطء شبكة الإنترنت', 'الشبكة بطيئة جداً في الطابق الثاني وتؤثر على العمل.',
            ['leave_type_id' => null, 'starts_on' => null, 'ends_on' => null, 'starts_at' => null, 'ends_at' => null], [],
        ));
        $this->at($this->today->subDays(6), fn () => $this->approve($problem, 'it.manager@demo.test'));
        $this->at($this->today->subDays(5), fn () => $this->approve($problem, 'hr.manager@demo.test'));
        $issueId = Memo::query()->whereKey($problem->id)->value('converted_issue_id');
        $issue = is_string($issueId) ? Issue::query()->find($issueId) : null;

        if ($issue !== null) {
            $this->at($this->today->subDays(4), fn () => app(ChangeIssueStatus::class)->handle($issue, IssueStatus::InProgress, 'تم التواصل مع مزوّد الخدمة.', $this->user('hr.manager@demo.test')));
        }
    }

    // ---- Store: catalog, stock, requests and handovers (personal custody), low stock --------------------------------

    private function store(): void
    {
        $keeper = $this->user('storekeeper@demo.test');
        Auth::setUser($keeper);
        $category = fn (string $ar, string $en) => app(SaveStoreCategory::class)->handle(null, ['name_ar' => $ar, 'name_en' => $en, 'is_active' => true]);
        $stationery = $category('قرطاسية', 'Stationery');
        $computers = $category('أجهزة حاسوب', 'Computers');
        $furniture = $category('أثاث', 'Furniture');
        $cleaning = $category('مواد تنظيف', 'Cleaning supplies');

        $catalog = [
            'paper' => [$stationery, 'ورق طباعة A4', 'A4 paper', 'ream', 'consumable', false, '20', '120'],
            'pens' => [$stationery, 'أقلام جاف', 'Ballpoint pens', 'box', 'consumable', false, '5', '30'],
            'toner' => [$stationery, 'حبر طابعة', 'Printer toner', 'piece', 'consumable', false, '5', '2'],
            'folders' => [$stationery, 'ملفات حافظة', 'Folders', 'pack', 'consumable', false, '10', '40'],
            'laptop' => [$computers, 'حاسوب محمول', 'Laptop', 'piece', 'returnable', true, '1', null],
            'monitor' => [$computers, 'شاشة 24 بوصة', '24-inch monitor', 'piece', 'returnable', false, '2', '8'],
            'keyboard' => [$computers, 'لوحة مفاتيح', 'Keyboard', 'piece', 'returnable', false, '3', '15'],
            'mouse' => [$computers, 'فأرة', 'Mouse', 'piece', 'returnable', false, '3', '20'],
            'headset' => [$computers, 'سماعة رأس', 'Headset', 'piece', 'returnable', false, '2', '10'],
            'chair' => [$furniture, 'كرسي مكتب', 'Office chair', 'piece', 'returnable', false, '2', '12'],
            'desk' => [$furniture, 'مكتب', 'Desk', 'piece', 'returnable', false, '1', '4'],
            'cabinet' => [$furniture, 'خزانة ملفات', 'Filing cabinet', 'piece', 'returnable', false, '1', '3'],
            'soap' => [$cleaning, 'سائل تنظيف', 'Cleaning liquid', 'litre', 'consumable', false, '10', '35'],
            'tissue' => [$cleaning, 'مناديل ورقية', 'Tissues', 'box', 'consumable', false, '10', '60'],
            'bags' => [$cleaning, 'أكياس نفايات', 'Bin bags', 'pack', 'consumable', false, '5', '25'],
        ];

        foreach ($catalog as $code => [$cat, $ar, $en, $unit, $kind, $serials, $min, $stock]) {
            $this->items[$code] = app(SaveStoreItem::class)->handle(null, [
                'category_id' => $cat->id, 'code' => strtoupper($code), 'name_ar' => $ar, 'name_en' => $en, 'unit' => $unit,
                'kind' => $kind, 'track_serials' => $serials, 'min_stock' => $min, 'is_active' => true,
            ]);

            if ($stock !== null) {
                $this->at($this->today->subDays(25), fn () => app(ReceiveStock::class)->handle($this->items[$code], $stock, [], $keeper, supplier: 'شركة الرافدين للتجهيزات'));
            }
        }

        $this->at($this->today->subDays(25), fn () => app(ReceiveStock::class)->handle($this->items['laptop'], '5', ['LT-2026-001', 'LT-2026-002', 'LT-2026-003', 'LT-2026-004', 'LT-2026-005'], $keeper, supplier: 'شركة بغداد للحاسبات'));

        // A consumable request, approved and handed over (acknowledged).
        $paper = $this->at($this->today->subDays(10), fn () => app(SubmitItemRequest::class)->handle($this->user('employee1@demo.test'), $this->employee('employee1@demo.test'), null, [['item_id' => $this->items['paper']->id, 'quantity' => '5']], 'لطباعة التقارير الشهرية'));
        $this->at($this->today->subDays(9), fn () => $this->approve($paper, 'support.manager@demo.test'));
        $this->at($this->today->subDays(9), fn () => $this->approve($paper, 'hr@demo.test'));
        $this->handOver($paper, $keeper, $this->today->subDays(8), 'employee1@demo.test');

        // A laptop (serial unit) → personal custody, acknowledged.
        $laptop = $this->at($this->today->subDays(12), fn () => app(SubmitItemRequest::class)->handle($this->user('noor.rubaie@demo.test'), $this->employee('noor.rubaie@demo.test'), null, [['item_id' => $this->items['laptop']->id, 'quantity' => '1']], 'جهاز للتدريب'));
        $this->at($this->today->subDays(11), fn () => $this->approve($laptop, 'it.manager@demo.test'));
        $this->at($this->today->subDays(11), fn () => $this->approve($laptop, 'hr.manager@demo.test'));
        $this->handOver($laptop, $keeper, $this->today->subDays(10), 'noor.rubaie@demo.test');

        // A department request by the head, approved and partly handed over; and one still at the manager.
        $shared = $this->at($this->today->subDays(6), fn () => app(SubmitItemRequest::class)->handle($this->user('ops.manager@demo.test'), $this->employee('ops.manager@demo.test'), $this->employee('ops.manager@demo.test')->department_id, [['item_id' => $this->items['chair']->id, 'quantity' => '4'], ['item_id' => $this->items['monitor']->id, 'quantity' => '2']], 'تجهيز مكتب العمليات'));
        $this->at($this->today->subDays(5), fn () => $this->approve($shared, 'hr@demo.test'));
        $this->at($this->today->subDays(4), function () use ($shared, $keeper): void {
            Auth::setUser($keeper);
            $line = $shared->refresh()->lines()->firstOrFail();
            app(HandoverService::class)->forRequest($shared->refresh(), [['line_id' => $line->id, 'quantity' => '2']], $keeper, 'الباقي عند توفر المخزون');
        });
        $this->at($this->today->subDays(1), fn () => app(SubmitItemRequest::class)->handle($this->user('employee4@demo.test'), $this->employee('employee4@demo.test'), null, [['item_id' => $this->items['headset']->id, 'quantity' => '1']], 'لاجتماعات الفيديو'));

        // Toner is below its minimum (2 < 5): the low-stock widget and alert.
    }

    private function handOver(ItemRequest $request, User $keeper, CarbonImmutable $on, string $receiver): void
    {
        $this->at($on, function () use ($request, $keeper, $receiver): void {
            Auth::setUser($keeper);
            $fresh = $request->refresh();
            $lines = [];

            foreach ($fresh->lines as $line) {
                $item = $line->item;
                $quantity = $line->quantity_approved ?? $line->quantity_requested;
                $entry = ['line_id' => $line->id, 'quantity' => $quantity];

                if ($item->track_serials) {
                    $entry['unit_ids'] = $item->units()->where('status', 'in_stock')->limit((int) $quantity)->get()->map(fn (StoreItemUnit $unit): string => $unit->id)->values()->all();
                    $entry['unit_ids'] = array_values($entry['unit_ids']);
                }

                $lines[] = $entry;
            }

            $handover = app(HandoverService::class)->forRequest($fresh, $lines, $keeper, null);
            app(HandoverService::class)->acknowledge($handover, $this->user($receiver));
        });
    }

    // ---- Rooms: department custody by room, conditions, a signed room count with a difference -----------------------

    private function rooms(): void
    {
        $hr = $this->user('hr.manager@demo.test');
        Auth::setUser($hr);
        $room = fn (string $dept, string $ar, string $en, string $code, bool $general = false, ?string $responsible = null) => app(CreateRoom::class)->handle([
            'department_id' => $this->employeeDepartment($dept), 'name_ar' => $ar, 'name_en' => $en, 'code' => $code, 'general' => $general,
            'responsible_employee_id' => $responsible === null ? null : $this->employee($responsible)->id, 'is_active' => true,
        ]);

        $dev = $room('it.manager@demo.test', 'غرفة المطورين', 'Developers room', 'IT-R1', false, 'employee2@demo.test');
        $servers = $room('it.manager@demo.test', 'غرفة الخوادم', 'Server room', 'IT-R2');
        $finance = $room('fin.manager@demo.test', 'غرفة المحاسبة', 'Accounts room', 'FIN-R1');
        $meeting = $room('hr.manager@demo.test', 'قاعة الاجتماعات', 'Meeting room', 'GEN-R1', true, 'storekeeper@demo.test');

        $line = $this->roomLine(...);
        $register = $this->registerRoom(...);

        $this->at($this->today->subDays(20), function () use ($register, $line, $dev, $servers, $finance, $meeting): void {
            $register($dev, [$line('مكيف هواء', '2', CustodyCondition::Used), $line('سبورة بيضاء', '1', CustodyCondition::New), $line('كرسي مكتب', '6', CustodyCondition::Used), $line('مكتب', '6', CustodyCondition::Used)]);
            $register($servers, [$line('خزانة خوادم', '1', CustodyCondition::Used, 'RK-7781'), $line('جهاز تكييف دقيق', '1', CustodyCondition::New, 'AC-5530'), $line('مزود طاقة احتياطي', '2', CustodyCondition::Damaged, null, 'بحاجة إلى صيانة')]);
            $register($finance, [$line('خزانة ملفات', '3', CustodyCondition::Used), $line('مروحة سقفية', '2', CustodyCondition::Used), $line('ستائر', '4', CustodyCondition::New)]);
            $register($meeting, [$line('طاولة اجتماعات', '1', CustodyCondition::Used), $line('كرسي اجتماعات', '12', CustodyCondition::Used), $line('جهاز عرض', '1', CustodyCondition::New, 'PJ-1002')]);
        });

        // A room count of the developers' room, signed by its responsible with one chair found damaged.
        $this->at($this->today->subDays(2), function () use ($dev): void {
            Auth::setUser($this->user('hr.manager@demo.test'));
            app(SaveCountSchedule::class)->handle(null, ['room_id' => $dev->id, 'department_id' => null, 'frequency' => 'quarterly', 'next_due_on' => $this->today->subDays(2)->toDateString(), 'is_active' => true]);
            app(ProcessInventoryCounts::class)->handle($this->today->subDays(2));
        });
        $count = InventoryCount::query()->where('room_id', $dev->id)->latest('created_at')->firstOrFail();
        $this->at($this->today->subDay(), function () use ($count): void {
            $responsible = $this->user('employee2@demo.test');
            Auth::setUser($responsible);
            $lines = [];

            foreach ($count->lines()->with('record.item')->get() as $countLine) {
                $isChair = $countLine->record->item->name_ar === 'كرسي مكتب';
                $lines[] = [
                    'id' => $countLine->id,
                    'counted_quantity' => (string) $countLine->expected_quantity,
                    'condition' => $isChair ? null : $countLine->condition,
                    'conditions' => $isChair ? [['condition' => 'used', 'quantity' => (string) ((int) $countLine->expected_quantity - 1)], ['condition' => 'damaged', 'quantity' => '1']] : null,
                    'note' => $isChair ? 'كرسي مكسور العجلات' : null,
                ];
            }

            app(SaveInventoryCountLines::class)->handle($count, $lines);
            app(SubmitInventoryCount::class)->handle($count->refresh(), $responsible, 'تم الجرد', DemoOrganizationSeeder::PASSWORD);
        });
    }

    /** @return array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null} */
    private function roomLine(string $name, string $qty, CustodyCondition $condition, ?string $serial = null, ?string $notes = null): array
    {
        return ['item_id' => null, 'item_name' => $name, 'quantity' => $qty, 'condition' => $condition, 'serial' => $serial, 'notes' => $notes];
    }

    /** @param  list<array{item_id: string|null, item_name: string|null, quantity: string, condition: CustodyCondition, serial: string|null, notes: string|null}>  $lines */
    private function registerRoom(Room $room, array $lines): void
    {
        $handover = app(RegisterRoomContents::class)->handle($room, $lines, $this->user('hr.manager@demo.test'));
        $receiver = User::query()->where('employee_id', $handover->received_by_employee_id)->first();

        if ($receiver instanceof User) {
            app(HandoverService::class)->acknowledge($handover, $receiver);
        }
    }

    // ---- Performance: last month's cycle, most evaluations submitted, an objection with HR's answer --------------------

    private function performance(): void
    {
        $opened = $this->today->startOfMonth()->addDay()->setTime(1, 0);
        $cycle = $this->at($opened, fn () => app(OpenPerformanceCycle::class)->handle($opened));

        if ($cycle === null) {
            return;
        }

        $cycle = $cycle->refresh(); // the snapshot of criteria is written after the cycle row
        $grades = [Grade::Excellent, Grade::VeryGood, Grade::Good, Grade::VeryGood, Grade::Good];
        $i = 0;

        foreach (EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->with('employee.department')->get() as $evaluation) {
            if ($evaluation->employee->department->code === 'FIN') {
                continue; // Finance is late: its evaluations stay drafts
            }

            // Heads of top-level departments are evaluated by HR (performance.manage), never by themselves.
            $evaluator = $evaluation->evaluated_by_administration
                ? collect(['hr.manager@demo.test', 'hr@demo.test'])->map(fn (string $e): User => $this->user($e))->first(fn (User $u): bool => $u->employee_id !== $evaluation->employee_id)
                : User::query()->where('employee_id', $evaluation->evaluator_employee_id)->first();

            if (! $evaluator instanceof User) {
                continue;
            }

            $scores = [];

            foreach ($cycle->criterionIds() as $n => $criterionId) {
                $scores[$criterionId] = $grades[($i + $n) % count($grades)];
            }

            $this->at($opened->addDays(2)->setTime(11, 0), function () use ($evaluation, $evaluator, $scores): void {
                app(SaveEvaluationScores::class)->handle($evaluation, $evaluator, $scores);
                app(SubmitEvaluation::class)->handle($evaluation->refresh(), $evaluator);
            });
            $i++;
        }

        $ack = $this->evaluationOf($cycle->id, 'employee2@demo.test');
        $objection = $this->evaluationOf($cycle->id, 'employee5@demo.test');

        if ($ack !== null) {
            $this->at($opened->addDays(3), fn () => app(AcknowledgeEvaluation::class)->handle($ack, $this->user('employee2@demo.test')));
        }

        if ($objection !== null) {
            $this->at($opened->addDays(3), fn () => app(CommentOnEvaluation::class)->handle($objection, $this->user('employee5@demo.test'), 'أعترض على درجة الالتزام بالوقت: كنت في دوام جزئي معتمد.', true));
            $this->at($opened->addDays(4), fn () => app(RespondToEvaluation::class)->handle($objection->refresh(), $this->user('hr.manager@demo.test'), 'تمت مراجعة الملاحظة مع المسؤول المباشر وستؤخذ بالحسبان.'));
        }

        $report = DepartmentReport::query()->where('cycle_id', $cycle->id)->where('department_id', $this->employeeDepartment('it.manager@demo.test'))->first();

        if ($report instanceof DepartmentReport) {
            $this->at($opened->addDays(2)->setTime(15, 0), fn () => app(SubmitDepartmentReport::class)->handle($report, $this->user('it.manager@demo.test'), 'أداء جيد للفريق هذا الشهر.'));
        }
    }

    private function evaluationOf(string $cycleId, string $email): ?EmployeeEvaluation
    {
        return EmployeeEvaluation::query()->where('cycle_id', $cycleId)->where('employee_id', $this->employee($email)->id)->first();
    }

    // ---- Complaints: one at each level (normal, confidential, very confidential, the CEO's own → Deputy, V30) ---------

    private function complaints(): void
    {
        $file = fn (string $who, ComplaintLevel $level, string $accused, string $subject, string $text) => app(FileComplaint::class)->handle(
            $this->user($who), $level, [['type' => ComplaintPartyType::Employee, 'id' => $this->employee($accused)->id]], $subject, $text,
        );

        $normal = $this->at($this->today->subDays(12), fn () => $file('employee3@demo.test', ComplaintLevel::Normal, 'employee1@demo.test', 'خلاف حول توزيع المهام', 'يتم تحميلي مهام إضافية دون تنسيق.'));
        $this->at($this->today->subDays(11), fn () => app(TakeComplaint::class)->handle($normal, $this->user('support.manager@demo.test')));
        $this->at($this->today->subDays(8), fn () => app(CloseComplaint::class)->handle($normal->refresh(), $this->user('support.manager@demo.test'), 'تم الاجتماع مع الطرفين وإعادة توزيع المهام.', [$this->employee('employee1@demo.test')->id]));

        $confidential = $this->at($this->today->subDays(5), fn () => $file('employee6@demo.test', ComplaintLevel::Confidential, 'it.manager@demo.test', 'معاملة غير منصفة', 'تم استبعادي من مشروع دون سبب واضح.'));
        $this->at($this->today->subDays(4), fn () => app(TakeComplaint::class)->handle($confidential, $this->user('hr@demo.test')));

        $this->at($this->today->subDays(3), fn () => $file('ali.tamimi@demo.test', ComplaintLevel::VeryConfidential, 'hr@demo.test', 'إفشاء معلومات شخصية', 'تم تداول معلومات من ملفي الشخصي.'));
        // V30: nobody files against the CEO; the CEO's own complaint against HR staff goes to the Deputy alone.
        $this->at($this->today->subDays(2), fn () => $file('ceo@demo.test', ComplaintLevel::VeryConfidential, 'admin@demo.test', 'تسريب تقييمات الأداء', 'تم تداول تقييمات أداء الموظفين خارج قسم الموارد البشرية.'));
    }

    // ---- Letters, warnings and a contract renewal case --------------------------------------------------------------

    private function letters(): void
    {
        $letter = $this->at($this->today->subDays(7), fn () => app(DraftThankYouLetter::class)->handle($this->user('hr.manager@demo.test'), $this->employee('ali.tamimi@demo.test')->id, 'شكر وتقدير', 'لجهوده المتميزة في إنجاز الحسابات الختامية قبل الموعد.'));
        $this->at($this->today->subDays(6), fn () => app(IssueThankYouLetter::class)->handle($letter, $this->user('ceo@demo.test')));

        $this->at($this->today->subDay(), fn () => app(CreateWarning::class)->handle($this->user('hr.manager@demo.test'), $this->employee('ahmed.shammari@demo.test')->id, $this->workday($this->today->subDays(4))->toDateString(), 'تأخر متكرر عن الدوام خلال الشهر الحالي.', []));

        $this->at($this->today, fn () => app(ProcessContractRenewals::class)->handle($this->today));
        $case = ContractRenewalCase::query()->latest('created_at')->first();

        if ($case instanceof ContractRenewalCase) {
            $this->at($this->today, fn () => app(RecommendRenewal::class)->handle($case, $this->user('hr@demo.test'), 'renew', 'أداء جيد ويوصي المدير بالتجديد.'));
        }
    }

    // ---- Training ----------------------------------------------------------------------------------------------------

    private function training(): void
    {
        $submit = fn (string $who, string $course, string $provider, int $daysAgo, string $hours) => app(SubmitTraining::class)->handle(
            $this->user($who), $this->employee($who)->id,
            ['course_name' => $course, 'provider' => $provider, 'starts_on' => $this->today->subDays($daysAgo)->toDateString(), 'ends_on' => $this->today->subDays($daysAgo - 2)->toDateString(), 'hours' => $hours],
            $this->pdf('certificate.pdf'),
        );

        $this->at($this->today->subDay(), fn () => $submit('employee6@demo.test', 'أساسيات الأمن السيبراني', 'المعهد الوطني للتدريب', 10, '18'));
        $approved = $this->at($this->today->subDays(15), fn () => $submit('omar.jabouri@demo.test', 'تطوير تطبيقات الويب', 'أكاديمية التقنية', 30, '24'));
        $this->at($this->today->subDays(14), fn () => app(ApproveTraining::class)->handle($approved, $this->user('hr@demo.test')));
        $rejected = $this->at($this->today->subDays(9), fn () => $submit('huda.saadi@demo.test', 'المحاسبة المتقدمة', 'مركز التطوير المالي', 20, '30'));
        $this->at($this->today->subDays(8), fn () => app(RejectTraining::class)->handle($rejected, $this->user('hr.manager@demo.test'), 'الشهادة غير مقروءة، يرجى رفع نسخة أوضح.'));
    }

    // ---- Recruitment: a candidate in each stage, one converted --------------------------------------------------------

    private function recruitment(): void
    {
        $hr = $this->user('hr.manager@demo.test');
        $title = fn (string $key) => JobTitle::query()->where('name_en', $key)->value('id');
        $candidate = function (string $name, string $email, string $dept, string $job, string $source) use ($hr, $title) {
            $c = app(SaveCandidate::class)->handle(null, ['full_name' => $name, 'phone' => '0780'.random_int(1000000, 9999999), 'email' => $email,
                'department_id' => $this->employeeDepartment($dept), 'job_title_id' => $title($job), 'source' => $source], $hr);

            return app(UploadCandidateCv::class)->handle($c, $this->pdf('cv.pdf'), $hr);
        };

        $this->at($this->today->subDays(2), fn () => $candidate('سجاد علي حسن', 'sajjad.cv@example.test', 'it.manager@demo.test', 'Software Developer', 'advert'));
        $interview = $this->at($this->today->subDays(6), fn () => $candidate('دعاء فلاح محمود', 'duaa.cv@example.test', 'fin.manager@demo.test', 'Accountant', 'referral'));
        $this->at($this->today->subDays(5), fn () => app(ChangeCandidateStage::class)->handle($interview, $hr, CandidateStage::Interview, $this->workday($this->today->addDays(3))->setTime(10, 0)->toIso8601String(), null, null));
        $this->at($this->today->subDays(4), fn () => app(AddCandidateNote::class)->handle($interview->refresh(), $this->user('fin.manager@demo.test'), CandidateNoteKind::Interview, 'مقابلة أولية جيدة، خبرة مناسبة في البرامج المحاسبية.'));
        $rejected = $this->at($this->today->subDays(10), fn () => $candidate('مهند سامي عبد', 'muhannad.cv@example.test', 'ops.manager@demo.test', 'Operations Officer', 'other'));
        $this->at($this->today->subDays(8), fn () => app(ChangeCandidateStage::class)->handle($rejected, $hr, CandidateStage::Rejected, null, RejectionReason::Experience, 'الخبرة أقل من المطلوب.'));
        $hired = $this->at($this->today->subDays(20), fn () => $candidate('بنين قاسم جواد', 'baneen.qasim@demo.test', 'ops.manager@demo.test', 'Operations Officer', 'advert'));
        $this->at($this->today->subDays(18), fn () => app(ChangeCandidateStage::class)->handle($hired, $hr, CandidateStage::Interview, $this->today->subDays(15)->setTime(11, 0)->toIso8601String(), null, null));
        $this->at($this->today->subDays(14), fn () => app(ChangeCandidateStage::class)->handle($hired->refresh(), $hr, CandidateStage::Accepted, null, null, 'مناسبة للوظيفة.'));
        $this->at($this->today->subDays(12), function () use ($hired): void {
            Auth::setUser($this->user('hr@demo.test')); // the head of HR doesn't hire into OPS; any HR member may
            $created = app(ConvertCandidate::class)->handle($hired->refresh(), ['employee_number' => 'E7007', 'fingerprint_id' => '7007', 'email' => 'baneen.qasim@demo.test', 'gender' => 'female', 'hire_date' => $this->today->subDays(10)->toDateString(), 'employment_type' => 'permanent'], $this->user('hr@demo.test'));
            $created['user']->forceFill(['password' => DemoOrganizationSeeder::PASSWORD, 'must_change_password' => false])->save();
        });
    }

    // ---- Correspondence: incoming / outgoing, a reply, a confidential letter with "concerns", an overdue one ----------

    private function correspondence(): void
    {
        $hr = $this->user('hr@demo.test');
        Auth::setUser($hr);
        $register = fn (array $data) => app(RegisterCorrespondence::class)->handle($hr, $data);

        $incoming = $this->at($this->today->subDays(9), fn () => $register(['direction' => 'incoming', 'letter_date' => $this->today->subDays(10)->toDateString(), 'counterparty' => 'وزارة المالية', 'subject' => 'طلب بيانات الموازنة', 'summary' => 'تزويد الوزارة ببيانات الموازنة التشغيلية.', 'is_confidential' => false, 'due_on' => $this->today->addDays(5)->toDateString(), 'external_reference' => 'MOF/2231']));
        $this->at($this->today->subDays(9), fn () => app(AssignCorrespondence::class)->handle($hr, $incoming, [$this->user('fin.manager@demo.test')->id]));
        $this->at($this->today->subDays(7), fn () => app(ChangeCorrespondenceStatus::class)->handle($this->user('fin.manager@demo.test'), $incoming->refresh(), CorrespondenceStatus::InProgress));
        $this->at($this->today->subDays(2), fn () => $register(['direction' => 'outgoing', 'letter_date' => $this->today->subDays(2)->toDateString(), 'counterparty' => 'وزارة المالية', 'subject' => 'جواب: طلب بيانات الموازنة', 'summary' => 'إرسال البيانات المطلوبة.', 'is_confidential' => false, 'in_reply_to_id' => $incoming->id]));

        $secret = $this->at($this->today->subDays(4), fn () => $register(['direction' => 'incoming', 'letter_date' => $this->today->subDays(5)->toDateString(), 'counterparty' => 'محكمة العمل', 'subject' => 'دعوى عمالية', 'summary' => 'تبليغ بدعوى مقامة على الشركة.', 'is_confidential' => true, 'due_on' => $this->today->addDays(10)->toDateString(), 'concerns' => [$this->employee('employee4@demo.test')->id]]));
        $this->at($this->today->subDays(4), fn () => app(AssignCorrespondence::class)->handle($hr, $secret, [$this->user('hr.manager@demo.test')->id]));
        $this->at($this->today->subDays(3), fn () => app(AddCorrespondenceComment::class)->handle($this->user('hr.manager@demo.test'), $secret->refresh(), 'تمت إحالته إلى المستشار القانوني.'));

        $overdue = $this->at($this->today->subDays(15), fn () => $register(['direction' => 'incoming', 'letter_date' => $this->today->subDays(16)->toDateString(), 'counterparty' => 'مديرية المرور', 'subject' => 'تجديد سنويات المركبات', 'summary' => 'تجديد سنويات مركبات الشركة.', 'is_confidential' => false, 'due_on' => $this->today->subDays(3)->toDateString()]));
        $this->at($this->today->subDays(15), fn () => app(AssignCorrespondence::class)->handle($hr, $overdue, [$this->user('ops.manager@demo.test')->id]));
    }

    // ---- Clearance: a former employee with personal custody ---------------------------------------------------------

    private function clearance(): void
    {
        $hr = $this->user('hr@demo.test');
        $leaver = $this->at($this->today->subDays(200), function () use ($hr): Employee {
            Auth::setUser($hr);
            $created = app(CreateEmployee::class)->handle([
                'employee_number' => 'E7090', 'fingerprint_id' => '7090', 'full_name_ar' => 'سيف عادل كاظم', 'full_name_en' => 'Saif Adel Kadhim', 'gender' => 'male',
                'email' => 'saif.kadhim@demo.test', 'department_id' => $this->employeeDepartment('ops.manager@demo.test'),
                'job_title_id' => JobTitle::query()->where('name_en', 'Driver')->value('id'),
                'hire_date' => $this->today->subDays(200)->toDateString(), 'employment_type' => 'permanent',
                'contract' => ['type' => 'permanent', 'starts_on' => $this->today->subDays(200)->toDateString(), 'salary' => '900000'],
            ]);
            $created['user']->forceFill(['password' => DemoOrganizationSeeder::PASSWORD, 'must_change_password' => false])->save();

            return $created['employee'];
        });

        $this->at($this->today->subDays(30), function () use ($leaver): void {
            $keeper = $this->user('storekeeper@demo.test');
            Auth::setUser($keeper);
            $handover = app(HandoverService::class)->direct(RecipientType::Employee, $leaver->id, null, [['item_id' => $this->items['keyboard']->id, 'quantity' => '1'], ['item_id' => $this->items['headset']->id, 'quantity' => '1']], $keeper, 'تجهيز مكتب', null);
            app(HandoverService::class)->acknowledge($handover, $this->user('saif.kadhim@demo.test'));
        });

        $this->at($this->today->subDays(2), fn () => app(TerminateEmployee::class)->handle($leaver->refresh(), $this->today->subDays(2)->toDateString(), 'استقالة', $hr));
        // The clearance opens after commit (EmployeeTerminated listener).
    }

    // ---- Helpers -----------------------------------------------------------------------------------------------------

    /**
     * Runs $fn at $when (the clock frozen there), then restores the real clock.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    private function at(CarbonImmutable $when, Closure $fn): mixed
    {
        Carbon::setTestNow($when);
        CarbonImmutable::setTestNow($when);

        try {
            return $fn();
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    /** The nearest working day on or before $day (Friday is the weekend). */
    private function workday(CarbonImmutable $day): CarbonImmutable
    {
        $day = $day->startOfDay();

        while ($day->isFriday() || Holiday::query()->whereDate('starts_on', '<=', $day->toDateString())->whereDate('ends_on', '>=', $day->toDateString())->exists()) {
            $day = $day->subDay();
        }

        return $day;
    }

    private function approve(Model $subject, string $email, ?string $note = null): void
    {
        $user = $this->user($email);
        Auth::setUser($user);
        app(ApprovalEngine::class)->approve($this->step($subject), $user, $note);
    }

    private function reject(Model $subject, string $email, string $reason): void
    {
        $user = $this->user($email);
        Auth::setUser($user);
        app(ApprovalEngine::class)->reject($this->step($subject), $user, $reason);
    }

    private function step(Model $subject): ApprovalInstanceStep
    {
        $instance = $subject->refresh()->getRelationValue('approvalInstance');
        $step = $instance instanceof ApprovalInstance ? $instance->steps()->where('status', 'pending')->orderBy('position')->first() : null;

        return $step instanceof ApprovalInstanceStep ? $step : throw new RuntimeException('No pending step on '.$subject::class.' '.$subject->getKey());
    }

    private function user(string $email): User
    {
        return User::query()->whereRaw('lower(email) = ?', [$email])->firstOrFail();
    }

    private function employee(string $email): Employee
    {
        return $this->user($email)->employee ?? throw new RuntimeException("{$email} has no employee record.");
    }

    private function employeeDepartment(string $email): string
    {
        return $this->employee($email)->department_id;
    }

    private function type(string $code): LeaveType
    {
        return LeaveType::query()->where('code', $code)->firstOrFail();
    }

    private function pdf(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'demo-pdf-');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }
}
