<?php

declare(strict_types=1);

/*
 * Shared support for the correspondence specs (PHASE_11_PLAN §0.5 CO1–CO7, X1, X2 (win over §8), §8, C4; FULL tier,
 * auditor 2, 2026-11-23). Not a test file. Every name the plan leaves open is fixed HERE (picks sent to the lead).
 *
 * PICKED CONTRACT:
 *  - POST correspondence {direction: incoming|outgoing, letter_date, counterparty, subject, summary?, is_confidential,
 *    due_on?, external_reference?, in_reply_to_id?, concerns: [employee_id…]} → 201 {data: {id, number}}: correspondence.manage;
 *  - GET correspondence?direction=&status=&assigned=me&q=&year=&overdue=1 (page-paginated, meta.total) for every signed-in
 *    user: only the letters the viewer may see (others: none, never a 403 that confirms anything);
 *  - GET / PATCH correspondence/{id}; POST …/assign {user_ids}; POST …/unassign {user_ids}; POST …/status {status};
 *    POST …/comments {body}; POST …/attachments (multipart `file`); GET …/attachments/{a}/link → {url} (5-min signed);
 *  - CO3: an assignee sets in_progress / closed; HR reopens a closed letter with status=in_progress (audited);
 *  - CO5 (lead pin): the `in_reply_to` key is ABSENT unless the viewer sees the referenced letter, else {id, number,
 *    direction} (also the reverse list);
 *  LEAD PINS (2026-11-23): numbers via DocumentNumber (year = registration year); tables correspondence + _assignees
 *  (removed_at) / _concerns / _comments / _attachments / _status_events, DB refuses DELETE and TRUNCATE; confidential
 *  audit rows keep no content ([confidential] mark); a concerned person (HR / CEO / Deputy included) → 404 everywhere;
 *  assigning a concerned person or a concern hitting an assignee → generic 422; first assign → assigned, last assignee
 *  removed → registered; closed is read-only until HR reopens (→ in_progress, audited); the overdue count / daily
 *  notice exclude letters concerning the receiving HR member.
 *  - CONFIRMED (lead): the reverse list key `replies`; the reminder command `correspondence:remind`.
 *  - notifications kind correspondence_assigned; dashboard (HR) key letters_overdue → correspondence?overdue=1;
 *    export list key correspondence.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

if (! function_exists('coWorld')) {
    /** CoreWorld: hr + admin (HR), ceo, deputy, employee, colleague, itManager, opsWorker, sysadmin … */
    function coWorld(): CoreWorld
    {
        return CoreWorld::build();
    }

    function coAs(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    function coCall(User $u, string $method, string $uri, array $body = []): TestResponse
    {
        coAs($u);
        DB::beginTransaction();
        try {
            $r = test()->json($method, $uri, $body);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $r;
    }

    /** HR registers a letter; returns [id, number]. */
    function coRegister(User $hr, array $extra = []): array
    {
        $r = coCall($hr, 'POST', '/api/v1/correspondence', [
            'direction' => 'incoming', 'letter_date' => now()->subDays(2)->toDateString(), 'counterparty' => 'وزارة العمل',
            'subject' => 'COSUBJ '.bin2hex(random_bytes(3)), 'summary' => 'COSUMMARY text', 'is_confidential' => false, ...$extra,
        ]);
        expect($r->status())->toBe(201, 'CORR: POST correspondence answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));

        return [(string) $r->json('data.id'), (string) $r->json('data.number')];
    }

    /** @return list<string> the letter ids of the viewer's list (one page of 100) */
    function coList(User $u, array $query = []): array
    {
        $r = coCall($u, 'GET', '/api/v1/correspondence?'.http_build_query([...$query, 'per_page' => 100]));
        if ($r->status() === 403) {
            return [];
        }
        expect($r->status())->toBe(200, 'CORR: the list answered '.$r->status());

        return collect((array) $r->json('data'))->pluck('id')->all();
    }

    function coAssign(User $hr, string $id, array $users): TestResponse
    {
        return coCall($hr, 'POST', "/api/v1/correspondence/{$id}/assign", ['user_ids' => array_map(fn (User $u): string => $u->id, $users)]);
    }
}
