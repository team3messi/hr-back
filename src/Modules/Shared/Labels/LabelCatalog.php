<?php

declare(strict_types=1);

namespace Modules\Shared\Labels;

use BackedEnum;
use Illuminate\Support\Facades\Cache;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Enums\PunchSource;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Enums\ScheduleSource;
use Modules\Circulars\Enums\CircularScope;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ComplaintEvent;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ComplaintStatus;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Complaints\Enums\MessageAudience;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Correspondence\Enums\CorrespondenceDirection;
use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Custody\Enums\CountFrequency;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Enums\ImportDisputeAction;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Employees\Models\EmploymentTypeRecord;
use Modules\Exports\Enums\ExportError;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Enums\ExportStatus;
use Modules\HrImports\Enums\HrImportChoice;
use Modules\HrImports\Enums\HrImportKind;
use Modules\HrImports\Enums\HrImportRowStatus;
use Modules\HrImports\Enums\HrImportStatus;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Leave\Enums\BalanceMode;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveCounting;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Enums\LeaveUnit;
use Modules\Leave\Enums\LedgerKind;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Enums\WarningSource;
use Modules\Letters\Enums\WarningStatus;
use Modules\Memos\Enums\IssueStatus;
use Modules\Memos\Enums\MemoStatus;
use Modules\Memos\Enums\MemoType;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\PeriodType;
use Modules\Recruitment\Enums\CandidateNoteKind;
use Modules\Recruitment\Enums\CandidateSource;
use Modules\Recruitment\Enums\CandidateStage;
use Modules\Recruitment\Enums\RejectionReason;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Enums\FeedScope;
use Modules\Requests\Enums\FeedType;
use Modules\Requests\Enums\RequestHistoryType;
use Modules\Shared\Enums\AuditAction;
use Modules\Store\Enums\HandoverKind;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreImportRowStatus;
use Modules\Store\Enums\StoreImportSheet;
use Modules\Store\Enums\StoreImportStatus;
use Modules\Store\Enums\StoreImportTemplate;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Training\Enums\TrainingStatus;
use Modules\Workflow\Enums\ActingAs;
use Modules\Workflow\Enums\ApprovalEventType;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\RequestType;
use Modules\Workflow\Enums\StepStatus;

/**
 * V32: the ONE labels dictionary. Screens never show a code: every code the API returns has a phrase in Arabic and
 * English (lang/{ar,en}/labels.php), served by GET labels as {group: {code: phrase}} in the request language (V28).
 * Codes with dots (permissions, some audit actions) are nested in the lang files and served flat ("a.b").
 *
 * Groups: every string-backed enum the API returns (ENUMS; tests/Feature/Shared/LabelsDictionaryTest fails when an enum
 * is missing here or a code has no phrase), roles, permissions, modules (the permission prefix), and the literal
 * code lists some resources send without an enum (LITERALS). Cached per language; the cache key carries the lang
 * files' modification times, so a new phrase is served at once (and `optimize:clear` empties it on deploy).
 */
final class LabelCatalog
{
    /** @var array<string, class-string<BackedEnum>> group → string-backed enum */
    public const array ENUMS = [
        'correction_status' => CorrectionStatus::class,
        'day_status' => DayStatus::class,
        'punch_source' => PunchSource::class,
        'assignment_scope' => AssignmentScope::class,
        'schedule_source' => ScheduleSource::class,
        'circular_scope' => CircularScope::class,
        'clearance_item_kind' => ClearanceItemKind::class,
        'clearance_item_status' => ClearanceItemStatus::class,
        'clearance_status' => ClearanceStatus::class,
        'complaint_access_action' => ComplaintAccessAction::class,
        'complaint_channel' => ComplaintChannel::class,
        'complaint_event' => ComplaintEvent::class,
        'complaint_level' => ComplaintLevel::class,
        'complaint_party_type' => ComplaintPartyType::class,
        'complaint_status' => ComplaintStatus::class,
        'forced_level_reason' => ForcedLevelReason::class,
        'message_audience' => MessageAudience::class,
        'viewer_role' => ViewerRole::class,
        'renewal_status' => RenewalStatus::class,
        'correspondence_direction' => CorrespondenceDirection::class,
        'correspondence_status' => CorrespondenceStatus::class,
        'count_frequency' => CountFrequency::class,
        'count_status' => CountStatus::class,
        'custody_condition' => CustodyCondition::class,
        'custody_status' => CustodyStatus::class,
        'holder_type' => HolderType::class,
        'import_dispute_action' => ImportDisputeAction::class,
        'import_dispute_status' => ImportDisputeStatus::class,
        'return_condition' => ReturnCondition::class,
        'employee_status' => EmployeeStatus::class,
        'gender' => Gender::class,
        'termination_request_status' => TerminationRequestStatus::class,
        'export_error' => ExportError::class,
        'export_format' => ExportFormat::class,
        'export_list' => ExportList::class,
        'export_status' => ExportStatus::class,
        'password_reset_request_kind' => PasswordResetRequestKind::class,
        'password_reset_request_status' => PasswordResetRequestStatus::class,
        'balance_mode' => BalanceMode::class,
        'day_part' => DayPart::class,
        'leave_counting' => LeaveCounting::class,
        'leave_request_status' => LeaveRequestStatus::class,
        'leave_unit' => LeaveUnit::class,
        'ledger_kind' => LedgerKind::class,
        'year_end_choice' => YearEndChoice::class,
        'payout_status' => PayoutStatus::class,
        'letter_kind' => LetterKind::class,
        'thank_you_status' => ThankYouStatus::class,
        'warning_decision' => WarningDecision::class,
        'warning_level' => WarningLevel::class,
        'warning_source' => WarningSource::class,
        'warning_status' => WarningStatus::class,
        'issue_status' => IssueStatus::class,
        'memo_status' => MemoStatus::class,
        'memo_type' => MemoType::class,
        'evaluation_status' => EvaluationStatus::class,
        'period_type' => PeriodType::class,
        'candidate_note_kind' => CandidateNoteKind::class,
        'candidate_source' => CandidateSource::class,
        'candidate_stage' => CandidateStage::class,
        'rejection_reason' => RejectionReason::class,
        'administrative_need_status' => AdministrativeNeedStatus::class,
        'fault_status' => FaultStatus::class,
        'feed_scope' => FeedScope::class,
        'feed_type' => FeedType::class,
        'request_history_type' => RequestHistoryType::class,
        'audit_action' => AuditAction::class,
        'handover_kind' => HandoverKind::class,
        'item_request_status' => ItemRequestStatus::class,
        'recipient_type' => RecipientType::class,
        'stock_movement_type' => StockMovementType::class,
        'hr_import_choice' => HrImportChoice::class,
        'hr_import_kind' => HrImportKind::class,
        'hr_import_row_status' => HrImportRowStatus::class,
        'hr_import_status' => HrImportStatus::class,
        'store_import_row_status' => StoreImportRowStatus::class,
        'store_import_sheet' => StoreImportSheet::class,
        'store_import_status' => StoreImportStatus::class,
        'store_import_template' => StoreImportTemplate::class,
        'store_item_kind' => StoreItemKind::class,
        'store_unit' => StoreUnit::class,
        'store_unit_status' => StoreUnitStatus::class,
        'training_status' => TrainingStatus::class,
        'acting_as' => ActingAs::class,
        'approval_event_type' => ApprovalEventType::class,
        'approver_kind' => ApproverKind::class,
        'instance_status' => InstanceStatus::class,
        'request_type' => RequestType::class,
        'step_status' => StepStatus::class,
    ];

    /** @var array<string, list<string>> code lists some resources return as literals (no enum class) */
    public const array LITERALS = [
        // V52: the built-in employment types; the names (and added types) come from the employment_types list.
        'employment_type' => ['permanent', 'fixed_term', 'part_time', 'trainee'],
        'complaint_access_actor' => ['system', 'complainant', 'disclosed', 'accused', 'assigned_handler', 'user'],
        'dashboard_widget_kind' => ['count', 'value', 'grouped'],
        'dashboard_group' => ['department', 'employment_type'],
        'export_kind' => ['report', 'list', 'workbook'],
        'balance_history_type' => ['ledger', 'consumed'],
        'evaluator_type' => ['administration', 'manager'],
        'store_import_row_kind' => ['room', 'line'],
        'store_item_availability' => ['available', 'out_of_stock'],
        // V46: the performance indicator of an employee (PerformanceFlags::LOW / REPEATED).
        'performance_flag' => ['low', 'repeated'],
        // V49: the kind of file an inventory count was filled from.
        'count_file_format' => ['xlsx', 'docx', 'pdf'],
        // POST auth/change-email: applied at once, or waiting for the link sent to the new address.
        'email_change_status' => ['applied', 'confirmation_sent'],
    ];

    /** @var array<string, list<string>> codes a resource returns beyond its enum (e.g. a status shown to some viewers) */
    public const array EXTRA = [
        'warning_status' => ['under_review'],
    ];

    /** @return array<string, list<string>> group → its codes */
    public function groups(): array
    {
        $groups = [];

        foreach (self::ENUMS as $group => $enum) {
            $groups[$group] = array_map(fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
        }

        foreach ([...self::LITERALS, ...self::EXTRA] as $group => $codes) {
            $groups[$group] = array_values(array_unique([...($groups[$group] ?? []), ...$codes]));
        }

        $groups['roles'] = array_map(fn (Role $role): string => $role->value, Role::cases());
        $groups['permissions'] = array_map(fn (Permission $permission): string => $permission->value, Permission::cases());
        $groups['modules'] = array_values(array_unique(array_map(fn (string $p): string => explode('.', $p)[0], $groups['permissions'])));

        return $groups;
    }

    /**
     * The dictionary in one language: {group: {code: phrase}} (cached).
     *
     * @return array<string, array<string, string>>
     */
    public function dictionary(string $locale): array
    {
        /** @var array<string, array<string, string>> $dictionary */
        $dictionary = Cache::rememberForever('labels:'.$locale.':'.$this->version(), fn (): array => $this->build($locale));

        // V52: HR edits this list at run time, so it is never served from the cache.
        foreach (EmploymentTypeRecord::query()->get() as $type) {
            $dictionary['employment_type'][$type->code] = $type->name($locale);
        }

        return $dictionary;
    }

    /** The phrase of one code (the code itself when it has none: LabelsDictionaryTest prevents that). */
    public function phrase(string $group, string $code, ?string $locale = null): string
    {
        if ($group === 'employment_type') {
            $type = EmploymentTypeRecord::query()->where('code', $code)->first();

            if ($type instanceof EmploymentTypeRecord) {
                return $type->name($locale);
            }
        }

        $phrase = __('labels.'.$group.'.'.$code, [], $locale);

        return is_string($phrase) && $phrase !== 'labels.'.$group.'.'.$code ? $phrase : $code;
    }

    /** @return array<string, array<string, string>> */
    private function build(string $locale): array
    {
        $dictionary = [];

        foreach ($this->groups() as $group => $codes) {
            foreach ($codes as $code) {
                $dictionary[$group][$code] = $this->phrase($group, $code, $locale);
            }
        }

        return $dictionary;
    }

    private function version(): string
    {
        $times = array_map(fn (string $l): int => is_file(lang_path($l.'/labels.php')) ? (int) filemtime(lang_path($l.'/labels.php')) : 0, ['ar', 'en']);

        return implode('-', $times);
    }
}
