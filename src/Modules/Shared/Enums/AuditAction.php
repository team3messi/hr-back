<?php

declare(strict_types=1);

namespace Modules\Shared\Enums;

enum AuditAction: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LoginThrottled = 'login_throttled';
    case Logout = 'logout';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case TemporaryPasswordIssued = 'temporary_password_issued';
    case RolesChanged = 'roles_changed';
    case RolePermissionsChanged = 'role_permissions_changed';
    case DocumentDownloaded = 'document_downloaded';
    case SettingChanged = 'setting_changed';
    case PageViewed = 'page_viewed';

    // Leave, approvals and delegation
    case ApprovalDecided = 'approval_decided';
    case DelegationCreated = 'delegation_created';
    case DelegationRevoked = 'delegation_revoked';
    case BalanceAdjusted = 'balance_adjusted';
    case LeaveRecorded = 'leave_recorded';
    case LeaveShortened = 'leave_shortened';

    // Exports: who exported which list (meta: list, format, filters, row_count; never row values).
    case ExportRequested = 'export.requested';
    case ExportDownloaded = 'export.downloaded';
    // Written by the export job when the file is built (meta: list, format, filters, row_count) or fails (row_count null, error_code).
    case ExportCompleted = 'export.completed';

    // M-6: a renewal / termination decider viewed the employee's salary on the case (meta: case type, employee_id; never the value).
    case SalaryViewed = 'salary_viewed';
    // Store workbook import (owner 2026-11-23).
    case StoreImportUploaded = 'store_import.uploaded';
    case StoreImportChoicesSaved = 'store_import.choices_saved';
    case StoreImportApplied = 'store_import.applied';
    // HR go-live imports (counts only, never a cell value).
    case HrImportUploaded = 'hr_import.uploaded';
    case HrImportApplied = 'hr_import.applied';
    case CustodyImportDisputed = 'custody_import.disputed';
    case CustodyImportDisputeRejected = 'custody_import.dispute_rejected';
    case CustodyImportDisputeUpheld = 'custody_import.dispute_upheld';
    // Correspondence (decisions CO1–CO7).
    case CorrespondenceRegistered = 'correspondence.registered';
    case CorrespondenceAssigned = 'correspondence.assigned';
    case CorrespondenceUnassigned = 'correspondence.unassigned';
    case CorrespondenceStatusChanged = 'correspondence.status_changed';
    case CorrespondenceReopened = 'correspondence.reopened';
    case CorrespondenceAttachmentAdded = 'correspondence.attachment_added';
    case CorrespondenceCommentAdded = 'correspondence.comment_added';
    // Recruitment (decisions R1–R9).
    case CandidateStageChanged = 'candidate.stage_changed';
    case CandidateNoteAdded = 'candidate.note_added';
    case CandidateCvUploaded = 'candidate.cv_uploaded';
    case CandidateConverted = 'candidate.converted';
    case CandidatePurged = 'candidate.purged';
    // Training (decisions T1–T8).
    case TrainingSubmitted = 'training.submitted';
    case TrainingApproved = 'training.approved';
    case TrainingRejected = 'training.rejected';
    case TrainingWithdrawn = 'training.withdrawn';
}
