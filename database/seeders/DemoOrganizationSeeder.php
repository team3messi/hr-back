<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Concerns\RefusesProduction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Actions\CreateContract;
use Modules\Employees\Actions\CreateEmployee;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;
use RuntimeException;

/**
 * The LOCAL demo organization (never in production): 5 departments (IT Support under IT), each with a head and 3–6
 * employees, HR with 3 members, the CEO, the Deputy CEO, the storekeeper and a system admin. Every known demo login
 * keeps its email, employee number, department and roles; all passwords are "password1" (no forced change).
 *
 * Employees are created through the real CreateEmployee action (job history, account, first contract), as an HR
 * member; heads are appointed afterwards (nobody hires into a department they head, H-26).
 */
class DemoOrganizationSeeder extends Seeder
{
    use RefusesProduction;

    public const string PASSWORD = 'password1';

    /** A contract end resolved at run time to 26 days ahead, so the demo always has a renewal case (30-day alert). */
    public const string RENEWAL = 'renewal';

    /** code => [name_ar, name_en, parent code] */
    private const array DEPARTMENTS = [
        'ADM' => ['الإدارة والموارد البشرية', 'Administration & HR', null],
        'IT' => ['تقنية المعلومات', 'Information Technology', null],
        'IT-SUP' => ['الدعم الفني', 'IT Support', 'IT'],
        'FIN' => ['المالية', 'Finance', null],
        'OPS' => ['العمليات', 'Operations', null],
    ];

    /** key => [name_ar, name_en] */
    private const array JOB_TITLES = [
        'hr_manager' => ['مدير الموارد البشرية', 'HR Manager'],
        'hr_officer' => ['مسؤول موارد بشرية', 'HR Officer'],
        'ceo' => ['المدير التنفيذي', 'Chief Executive Officer'],
        'deputy' => ['معاون المدير التنفيذي', 'Deputy CEO'],
        'storekeeper' => ['أمين المخزن', 'Storekeeper'],
        'it_manager' => ['مدير تقنية المعلومات', 'IT Manager'],
        'developer' => ['مطوّر برمجيات', 'Software Developer'],
        'support_lead' => ['رئيس الدعم الفني', 'Support Lead'],
        'support' => ['فني دعم', 'Support Technician'],
        'fin_manager' => ['المدير المالي', 'Finance Manager'],
        'accountant' => ['محاسب', 'Accountant'],
        'ops_manager' => ['مدير العمليات', 'Operations Manager'],
        'ops_officer' => ['موظف عمليات', 'Operations Officer'],
        'driver' => ['سائق', 'Driver'],
    ];

    /**
     * email => [number, department, roles, heads, name_ar, name_en, gender, job title, employment type, hire date,
     * contract end (null = open-ended), monthly salary IQD, locale]
     *
     * @var array<string, array{0: string, 1: string, 2: list<Role>, 3: bool, 4: string, 5: string, 6: string, 7: string, 8: string, 9: string, 10: string|null, 11: string, 12: string}>
     */
    public const array PEOPLE = [
        // HR first (the bootstrap actor), then everyone else.
        'hr@demo.test' => ['E2002', 'ADM', [Role::Hr], false, 'عهد معاذ الحصين', 'Ahd Muath Al-Hussain', 'female', 'hr_officer', 'permanent', '2021-03-01', null, '1450000', 'ar'],
        'hr.manager@demo.test' => ['E2001', 'ADM', [Role::Hr], true, 'أمين خالد السيف', 'Amin Khalid Al-Saif', 'male', 'hr_manager', 'permanent', '2018-09-15', null, '2300000', 'ar'],
        'admin@demo.test' => ['E58122', 'ADM', [Role::Hr], false, 'أدهم ناصر العقل', 'Adham Nasser Al-Aql', 'male', 'hr_officer', 'permanent', '2022-01-10', null, '1300000', 'ar'],
        'ceo@demo.test' => ['E3001', 'ADM', [Role::Ceo], false, 'مختار عادل الداوود', 'Mukhtar Adel Al-Dawood', 'male', 'ceo', 'permanent', '2015-01-01', null, '4500000', 'ar'],
        'deputy.ceo@demo.test' => ['E3002', 'ADM', [Role::DeputyCeo], false, 'لمى مضر الفدا', 'Lama Mudar Al-Fida', 'female', 'deputy', 'permanent', '2016-05-01', null, '3800000', 'ar'],
        'storekeeper@demo.test' => ['E5001', 'ADM', [Role::Storekeeper], false, 'أناهيد سالم الشيباني', 'Anahid Salem Al-Shaibani', 'female', 'storekeeper', 'permanent', '2019-11-01', null, '1100000', 'ar'],

        'it.manager@demo.test' => ['E4001', 'IT', [], true, 'سمية علي الشهري', 'Sumaya Ali Al-Shehri', 'female', 'it_manager', 'permanent', '2017-02-01', null, '2600000', 'ar'],
        'employee2@demo.test' => ['E1002', 'IT', [], false, 'غصون عوني الحميد', 'Ghusoon Awni Al-Hameed', 'female', 'developer', 'permanent', '2020-06-01', null, '1700000', 'ar'],
        'employee4@demo.test' => ['E1004', 'IT', [], false, 'حامد فراس الصامل', 'Hamed Firas Al-Samel', 'male', 'developer', 'fixed_term', '2025-01-01', '2027-03-31', '1500000', 'ar'],
        'employee6@demo.test' => ['E1006', 'IT', [], false, 'سوزان رامي الفيفي', 'Suzan Rami Al-Fifi', 'female', 'developer', 'permanent', '2023-04-15', null, '1550000', 'en'],
        'omar.jabouri@demo.test' => ['E1007', 'IT', [], false, 'عمر حسين الجبوري', 'Omar Hussein Al-Jabouri', 'male', 'developer', 'permanent', '2024-02-01', null, '1400000', 'ar'],
        'noor.rubaie@demo.test' => ['E1008', 'IT', [], false, 'نور كريم الربيعي', 'Noor Kareem Al-Rubaie', 'female', 'developer', 'trainee', '2026-09-01', '2027-02-28', '600000', 'ar'],

        'support.manager@demo.test' => ['E4002', 'IT-SUP', [], true, 'عبدالعزيز يوسف سقا', 'Abdulaziz Yousef Saqqa', 'male', 'support_lead', 'permanent', '2018-03-01', null, '1900000', 'ar'],
        'employee1@demo.test' => ['E1001', 'IT-SUP', [], false, 'ريهام جاسم الشيباني', 'Riham Jasim Al-Shaibani', 'female', 'support', 'permanent', '2021-08-01', null, '1150000', 'ar'],
        'employee3@demo.test' => ['E1003', 'IT-SUP', [], false, 'إسراء حسان العقل', 'Israa Hassan Al-Aql', 'female', 'support', 'permanent', '2022-10-01', null, '1100000', 'ar'],
        'employee5@demo.test' => ['E1005', 'IT-SUP', [], false, 'راية عبدالمجيد القحطاني', 'Raya Abdulmajeed Al-Qahtani', 'female', 'support', 'part_time', '2024-05-01', null, '700000', 'ar'],
        'mustafa.obaidi@demo.test' => ['E1009', 'IT-SUP', [], false, 'مصطفى أحمد العبيدي', 'Mustafa Ahmed Al-Obaidi', 'male', 'support', 'permanent', '2025-03-01', null, '1050000', 'ar'],

        'fin.manager@demo.test' => ['E6001', 'FIN', [], true, 'زينب محمد الكعبي', 'Zainab Mohammed Al-Kaabi', 'female', 'fin_manager', 'permanent', '2016-10-01', null, '2500000', 'ar'],
        'ali.tamimi@demo.test' => ['E6002', 'FIN', [], false, 'علي صباح التميمي', 'Ali Sabah Al-Tamimi', 'male', 'accountant', 'permanent', '2019-01-15', null, '1350000', 'ar'],
        'huda.saadi@demo.test' => ['E6003', 'FIN', [], false, 'هدى ماجد الساعدي', 'Huda Majid Al-Saadi', 'female', 'accountant', 'permanent', '2020-09-01', null, '1300000', 'ar'],
        'karrar.mousawi@demo.test' => ['E6004', 'FIN', [], false, 'كرار جعفر الموسوي', 'Karrar Jaafar Al-Mousawi', 'male', 'accountant', 'fixed_term', '2025-12-01', self::RENEWAL, '1200000', 'ar'],
        'rana.khafaji@demo.test' => ['E6005', 'FIN', [], false, 'رنا سعد الخفاجي', 'Rana Saad Al-Khafaji', 'female', 'accountant', 'permanent', '2023-07-01', null, '1250000', 'ar'],

        'ops.manager@demo.test' => ['E7001', 'OPS', [], true, 'حيدر عباس الزبيدي', 'Haidar Abbas Al-Zubaidi', 'male', 'ops_manager', 'permanent', '2017-06-01', null, '2400000', 'ar'],
        'yasser.dulaimi@demo.test' => ['E7002', 'OPS', [], false, 'ياسر خليل الدليمي', 'Yasser Khalil Al-Dulaimi', 'male', 'ops_officer', 'permanent', '2018-04-01', null, '1200000', 'ar'],
        'maryam.hashimi@demo.test' => ['E7003', 'OPS', [], false, 'مريم طارق الهاشمي', 'Maryam Tariq Al-Hashimi', 'female', 'ops_officer', 'permanent', '2021-11-01', null, '1150000', 'ar'],
        'ahmed.shammari@demo.test' => ['E7004', 'OPS', [], false, 'أحمد فاضل الشمري', 'Ahmed Fadhel Al-Shammari', 'male', 'driver', 'permanent', '2016-08-01', null, '950000', 'ar'],
        'fatima.ani@demo.test' => ['E7005', 'OPS', [], false, 'فاطمة وليد العاني', 'Fatima Waleed Al-Ani', 'female', 'ops_officer', 'part_time', '2024-09-01', null, '650000', 'ar'],
        'hassan.bayati@demo.test' => ['E7006', 'OPS', [], false, 'حسن رعد البياتي', 'Hassan Raad Al-Bayati', 'male', 'ops_officer', 'trainee', '2026-10-01', '2027-03-31', '550000', 'ar'],
    ];

    /** Custody follow-up people (department code => email). */
    private const array FOLLOWERS = ['IT' => 'employee2@demo.test', 'OPS' => 'yasser.dulaimi@demo.test'];

    /** @var array<string, Department> */
    private array $departments = [];

    /** @var array<string, JobTitle> */
    private array $titles = [];

    /** @var array<string, Employee> */
    private array $employees = [];

    public function run(CreateEmployee $createEmployee): void
    {
        if (User::query()->whereRaw('lower(email) = ?', ['hr@demo.test'])->exists()) {
            throw new RuntimeException('The demo organization already exists: run `php artisan hr:demo-reset` for a fresh demo.');
        }

        foreach (self::DEPARTMENTS as $code => [$ar, $en, $parent]) {
            $this->departments[$code] = Department::query()->create([
                'code' => $code, 'name_ar' => $ar, 'name_en' => $en, 'is_active' => true,
                'parent_id' => $parent === null ? null : $this->department($parent)->id,
            ]);
        }

        $this->department('ADM')->forceFill(['is_admin_hr' => true])->save();

        foreach (self::JOB_TITLES as $key => [$ar, $en]) {
            $this->titles[$key] = JobTitle::query()->create(['name_ar' => $ar, 'name_en' => $en, 'is_active' => true]);
        }

        $actor = null;

        foreach (self::PEOPLE as $email => $person) {
            [$number, $code, $roles, , $nameAr, $nameEn, $gender, $title, $type, $hired, $ends, $salary, $locale] = $person;
            $ends = $ends === self::RENEWAL ? now()->addDays(26)->toDateString() : $ends;

            if ($actor instanceof User) {
                Auth::setUser($actor);
            }

            $created = $createEmployee->handle([
                'employee_number' => $number,
                'fingerprint_id' => ltrim(preg_replace('/\D/', '', $number) ?? '', '0'),
                'full_name_ar' => $nameAr,
                'full_name_en' => $nameEn,
                'gender' => $gender,
                'email' => $email,
                'phone' => '0770'.str_pad(substr(preg_replace('/\D/', '', $number) ?? '0', -7), 7, '0', STR_PAD_LEFT),
                'department_id' => $this->department($code)->id,
                'job_title_id' => ($this->titles[$title] ?? throw new RuntimeException("No job title {$title}."))->id,
                'hire_date' => $hired,
                'employment_type' => $type,
                // The bootstrap HR member has no actor yet: its contract is added below by another HR member.
                'contract' => $actor instanceof User ? ['type' => $type, 'starts_on' => $hired, 'ends_on' => $ends, 'salary' => $salary] : null,
            ]);

            $user = $created['user'];
            $user->forceFill(['password' => self::PASSWORD, 'must_change_password' => false, 'is_active' => true, 'locale' => $locale])->save();
            $user->syncRoles([Role::Employee->value, ...array_map(fn (Role $role): string => $role->value, $roles)]);
            $this->employees[$email] = $created['employee'];
            $actor ??= $user->fresh();
        }

        // The bootstrap HR member's own contract, by another HR member (H-04).
        Auth::setUser($this->user('admin@demo.test'));
        app(CreateContract::class)->handle(
            $this->employeeOf('hr@demo.test'), EmploymentType::Permanent, '2021-03-01', null, null, null, '1450000',
        );

        foreach (self::PEOPLE as $email => $person) {
            if ($person[3]) {
                $this->department($person[1])->forceFill(['manager_employee_id' => $this->employeeOf($email)->id])->save();
            }
        }

        foreach (self::FOLLOWERS as $code => $email) {
            DepartmentCustodyFollower::query()->create([
                'department_id' => $this->department($code)->id,
                'employee_id' => $this->employeeOf($email)->id,
                'appointed_by_user_id' => $this->user($this->headEmail($code))->id,
                'appointed_at' => now(),
            ]);
        }

        $admin = User::factory()->create(['name' => 'مدير النظام', 'email' => 'sysadmin@demo.test', 'locale' => 'ar']);
        $admin->forceFill(['password' => self::PASSWORD, 'must_change_password' => false, 'is_active' => true])->save();
        $admin->syncRoles([Role::SystemAdmin->value]);

        Auth::forgetUser();
    }

    /** @return list<array{email: string, number: string, roles: string, department: string, heads: string}> the login table */
    public static function logins(): array
    {
        $rows = [];

        foreach (User::query()->with(['employee.department', 'roles'])->orderBy('email')->get() as $user) {
            $employee = $user->employee;
            $rows[] = [
                'email' => $user->email ?? '—',
                'number' => $employee instanceof Employee ? $employee->employee_number : '—',
                'roles' => $user->getRoleNames()->implode(', '),
                'department' => $employee instanceof Employee ? $employee->department->code : '—',
                'heads' => $employee instanceof Employee ? Department::query()->where('manager_employee_id', $employee->id)->pluck('code')->implode(', ') : '',
            ];
        }

        return $rows;
    }

    private function department(string $code): Department
    {
        return $this->departments[$code] ?? throw new RuntimeException("No department {$code}.");
    }

    private function employeeOf(string $email): Employee
    {
        return $this->employees[$email] ?? throw new RuntimeException("No employee {$email}.");
    }

    private function user(string $email): User
    {
        return User::query()->whereRaw('lower(email) = ?', [$email])->firstOrFail();
    }

    private function headEmail(string $code): string
    {
        foreach (self::PEOPLE as $email => $person) {
            if ($person[1] === $code && $person[3]) {
                return $email;
            }
        }

        throw new RuntimeException("No head for {$code}.");
    }
}
