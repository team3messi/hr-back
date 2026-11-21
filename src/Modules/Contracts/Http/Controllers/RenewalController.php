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
use Modules\Contracts\Services\RenewalAccess;
use Modules\Identity\Models\User;

/**
 * Contract renewals (§14, G2, V3, V13). HR (`contracts.renewals.manage`) prepares and informs; the Deputy CEO
 * (`contracts.renewals.decide`) decides, except a case about the Deputy CEO, which the CEO decides. The subject never
 * sees or acts on their own case; HR never decides; department managers have no access. Authorization comes before
 * validation in every action (and is re-checked on the locked case).
 *
 * @tags Contracts: renewals
 */
final class RenewalController
{
    public function __construct(private RenewalAccess $access) {}

    /** List renewal cases (?status), soonest end first: HR all but their own; the Deputy CEO what they decide; the CEO the Deputy CEO's cases. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->user($request);
        abort_unless($this->access->canList($user), 403);
        $request->validate(['status' => ['sometimes', Rule::enum(RenewalStatus::class)], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return RenewalCaseResource::collection($this->access->visibleTo(ContractRenewalCase::query(), $user)
            ->with('employee')
            ->when($request->has('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderBy('ends_on')->orderBy('id')
            ->paginate($request->integer('per_page', 15)));
    }

    /** Show a renewal case. */
    public function show(Request $request, ContractRenewalCase $renewal): RenewalCaseResource
    {
        abort_unless($this->access->canView($this->user($request), $renewal), 404); // a case you may not see doesn't exist for you

        return new RenewalCaseResource($renewal->load('employee'));
    }

    /** HR's recommendation (renew | not_renew + notes); revisable until the decision. The Deputy CEO (or the CEO) is notified. */
    public function recommend(Request $request, ContractRenewalCase $renewal, RecommendRenewal $action): RenewalCaseResource
    {
        $this->visible($request, $renewal);
        abort_unless($this->access->canPrepare($this->user($request), $renewal), 403);
        $request->validate(['recommendation' => ['required', Rule::in(['renew', 'not_renew'])], 'notes' => ['sometimes', 'nullable', 'string', 'max:5000']]);

        return new RenewalCaseResource($action->handle($renewal, $this->user($request), $request->string('recommendation')->toString(), $request->filled('notes') ? $request->string('notes')->toString() : null)->load('employee'));
    }

    /**
     * The decision (renew | not_renew + note), after HR's recommendation.
     *
     * The Deputy CEO (`contracts.renewals.decide`); a case about the Deputy CEO only by the CEO; never the subject, never HR.
     */
    public function decide(Request $request, ContractRenewalCase $renewal, DecideRenewal $action): RenewalCaseResource
    {
        $this->visible($request, $renewal);
        abort_unless($this->access->canDecide($this->user($request), $renewal), 403);
        $request->validate(['decision' => ['required', Rule::in(['renew', 'not_renew'])], 'note' => ['sometimes', 'nullable', 'string', 'max:5000']]);

        return new RenewalCaseResource($action->handle($renewal, $this->user($request), $request->string('decision')->toString(), $request->filled('note') ? $request->string('note')->toString() : null)->load('employee'));
    }

    /** HR records that the employee was informed (+ optional new contract link and generated letter), due within N working days of the decision. */
    public function inform(Request $request, ContractRenewalCase $renewal, InformRenewal $action): RenewalCaseResource
    {
        $this->visible($request, $renewal);
        abort_unless($this->access->canPrepare($this->user($request), $renewal), 403);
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

    /** A case the user may not see answers 404 (the subject can't learn a case about them exists). */
    private function visible(Request $request, ContractRenewalCase $renewal): void
    {
        abort_unless($this->access->canView($this->user($request), $renewal), 404);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
