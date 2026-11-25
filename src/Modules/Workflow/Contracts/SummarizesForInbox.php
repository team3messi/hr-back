<?php

declare(strict_types=1);

namespace Modules\Workflow\Contracts;

use Modules\Identity\Models\User;

/**
 * A request shown in the approvals inbox with a type-agnostic summary. Implemented next to Approvable by every
 * request model. The title is built only from what the approver may already see on the request: never a salary, never
 * a restricted (medical) leave type for a viewer who may not see it, never confidential content.
 */
interface SummarizesForInbox
{
    /**
     * The relations inboxTitle() reads, eager-loaded once per request type for a whole inbox page.
     *
     * @return list<string>
     */
    public static function inboxRelations(): array;

    /** The document number (e.g. IR-2026-0005), or null for a type without one. */
    public function inboxReference(): ?string;

    /** A short summary line in the request language, for this viewer. */
    public function inboxTitle(?User $viewer): string;
}
