<?php

declare(strict_types=1);

namespace Modules\Contracts\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Modules\Contracts\Actions\DecideRenewal;
use Modules\Contracts\Actions\InformRenewal;
use Modules\Contracts\Actions\RecommendRenewal;
use Modules\Contracts\Enums\RenewalStatus;
use Modules\Contracts\Http\Resources\RenewalCaseResource;
use Modules\Contracts\Models\ContractRenewalCase;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Contract renewals (§14): HR (`contracts.renewals.manage`) and Administration (`contracts.renewals.decide`) only;
 * department managers are not involved. Nobody recommends, decides or informs on their own case. Authorization comes
 * before validation in every action.
 *
 * @tags Contracts: renewals
 */
final class RenewalController
{
    /** List renewal cases (?status), soonest end first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->user($request);
        abort_unless($user->can(Permission::ContractRenewalsManage->value) || $user->can(Permission::ContractRenewalsDecide->value), 403);
        $request->validate(['status' => ['sometimes', Rule::enum(RenewalStatus::class)], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return RenewalCaseResource::collection(ContractRenewalCase::query()
            ->with('employee')
            ->when($request->has('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderBy('ends_on')->orderBy('id')
            ->paginate($request->integer('per_page', 15)));
    }

    /** Show a renewal case. */
    public function show(Request $request, ContractRenewalCase $renewal): RenewalCaseResource
    {
        $user = $this->user($request);
        abort_unless($user->can(Permission::ContractRenewalsManage->value) || $user->can(Permission::ContractRenewalsDecide->value), 403);

        return new RenewalCaseResource($renewal->load('employee'));
    }

    /** HR's recommendation (renew | not_renew + notes); revisable until the decision. */
    public function recommend(Request $request, ContractRenewalCase $renewal, RecommendRenewal $action): RenewalCaseResource
    {
        $this->authorizeAct($request, $renewal, Permission::ContractRenewalsManage);
        $request->validate(['recommendation' => ['required', Rule::in(['renew', 'not_renew'])], 'notes' => ['sometimes', 'nullable', 'string', 'max:5000']]);

        return new RenewalCaseResource($action->handle($renewal, $this->user($request), $request->string('recommendation')->toString(), $request->filled('notes') ? $request->string('notes')->toString() : null)->load('employee'));
    }

    /** Administration's decision (renew | not_renew + note), after HR's recommendation. */
    public function decide(Request $request, ContractRenewalCase $renewal, DecideRenewal $action): RenewalCaseResource
    {
        $this->authorizeAct($request, $renewal, Permission::ContractRenewalsDecide);
        $request->validate(['decision' => ['required', Rule::in(['renew', 'not_renew'])], 'note' => ['sometimes', 'nullable', 'string', 'max:5000']]);

        return new RenewalCaseResource($action->handle($renewal, $this->user($request), $request->string('decision')->toString(), $request->filled('note') ? $request->string('note')->toString() : null)->load('employee'));
    }

    /** HR records that the employee was informed (+ optional new contract link and generated letter). */
    public function inform(Request $request, ContractRenewalCase $renewal, InformRenewal $action): RenewalCaseResource
    {
        $this->authorizeAct($request, $renewal, Permission::ContractRenewalsManage);
        $request->validate([
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'new_contract_id' => ['sometimes', 'nullable', 'uuid'],
            'generate_letter' => ['sometimes', 'boolean'],
        ]);

        return new RenewalCaseResource($action->handle(
            $renewal,
            $this->user($request),
            $request->filled('note') ? $request->string('note')->toString() : null,
            $request->filled('new_contract_id') ? $request->string('new_contract_id')->toString() : null,
            $request->boolean('generate_letter'),
        )->load('employee'));
    }

    /** The permission, and never on one's own renewal case (owner decision, Phase 7 review). */
    private function authorizeAct(Request $request, ContractRenewalCase $renewal, Permission $permission): void
    {
        $user = $this->user($request);

        abort_unless($user->can($permission->value) && $user->employee_id !== $renewal->employee_id, 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
