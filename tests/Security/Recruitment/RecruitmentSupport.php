<?php

declare(strict_types=1);

/*
 * Shared support for the recruitment specs (PHASE_11_PLAN §0.5 R1–R9 (win over §6), §6; FULL tier, auditor 2,
 * 2026-11-23). Not a test file. Every name the plan leaves open is fixed HERE (picks sent to the lead).
 *
 * PICKED CONTRACT (confirmed by the lead 2026-11-23):
 *  - `recruitment.manage` (new, SENSITIVE, HR's by default);
 *  - POST candidates {full_name, phone?, email?, department_id, job_title_id?, source: referral|advert|other} → 201 {data.id};
 *    GET candidates?q=&stage=&department_id= (page-paginated); GET / PATCH candidates/{id};
 *  - POST candidates/{id}/stage {stage: new|interview|accepted|rejected, interview_at? (interview),
 *    rejection_reason? (rejected: qualifications|experience|salary_expectation|position_filled|withdrew|other),
 *    rejection_note?};
 *  - GET / POST candidates/{id}/notes {kind: interview|general, body};
 *  - POST candidates/{id}/cv (multipart `cv`); GET candidates/{id}/cv-link → {url} (5-min signed, bound, re-checked);
 *  - POST candidates/{id}/convert: the POST employees fields CreateEmployee needs, pre-filled from the candidate (name,
 *    phone, email, department, job title) → 201 {data.employee_id}; the candidate becomes read-only (LEAD PIN);
 *  - the daily purge: artisan `recruitment:purge`;
 *  - notification kinds recruitment_candidate_new, recruitment_interview_scheduled, recruitment_notes_added.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

if (! function_exists('rcWorld')) {
    function rcWorld(): CoreWorld
    {
        return CoreWorld::build(); // gm (gmManager) ⊃ it (itManager); hrd (hr = head); ops; admin (HR) in ops; ceo; deputy; sysadmin
    }

    function rcAs(User $u): void
    {
        app('auth')->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    function rcCall(User $u, string $method, string $uri, array $body = []): TestResponse
    {
        rcAs($u);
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

    /** HR creates a candidate for $departmentId; returns its id. */
    function rcCandidate(User $hr, string $departmentId, array $extra = []): string
    {
        $r = rcCall($hr, 'POST', '/api/v1/candidates', ['full_name' => 'مرشح '.bin2hex(random_bytes(3)), 'phone' => '07801112233',
            'email' => 'cand'.bin2hex(random_bytes(3)).'@example.test', 'department_id' => $departmentId, 'source' => 'advert', ...$extra]);
        expect($r->status())->toBe(201, 'RECRUIT: POST candidates answered '.$r->status().' '.mb_substr((string) $r->getContent(), 0, 300));

        return (string) $r->json('data.id');
    }

    function rcStage(User $u, string $id, string $stage, array $extra = []): TestResponse
    {
        return rcCall($u, 'POST', "/api/v1/candidates/{$id}/stage", ['stage' => $stage, ...$extra]);
    }

    function rcNote(User $u, string $id, string $kind, string $body): TestResponse
    {
        return rcCall($u, 'POST', "/api/v1/candidates/{$id}/notes", ['kind' => $kind, 'body' => $body]);
    }

    /** @return list<string> the candidate ids of the viewer's list (403 → []) */
    function rcList(User $u, array $query = []): array
    {
        $r = rcCall($u, 'GET', '/api/v1/candidates?'.http_build_query([...$query, 'per_page' => 100]));

        return $r->status() === 200 ? collect((array) $r->json('data'))->pluck('id')->all() : [];
    }
}
