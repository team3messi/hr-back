<?php

declare(strict_types=1);

/*
 * F3 "flag ⇔ endpoint" harness (PHASE_10_PLAN §2 item 5, §6b "abilities naming"). Not a test file: the F3 tests
 * require it. It probes ONE record (a scenario) for a set of actor accounts:
 *
 *   1. GET the record (the show endpoint, or the row of the list endpoint for families without a show route) as the
 *      actor. 403/404 = the actor cannot see it: no flags exist for it, recorded as "invisible" (not a failure).
 *   2. Read `data.abilities` (the list row's `abilities`). Every key derived from the scenario's action routes must be
 *      present and boolean (§6b: "a key is present on every row of that resource type, for every viewer").
 *      When both the show and the list endpoint are given, the list row (if the actor's list contains it) must carry
 *      the same abilities as the show response.
 *   3. Call every action route with a VALID body, each inside its own savepoint (DB::beginTransaction / rollBack) so
 *      the actions never affect each other, and assert: flag === true ⇔ 2xx; flag === false ⇒ 403, 404, 409 or 422.
 *
 * Key naming (§6b): last path segment of the action route (hyphens → underscores); PATCH/PUT on the record itself →
 * `update`; DELETE on the record → `delete`; GET of an owned sub-resource → `view_<segment>`.
 *
 * Harness self-check ("sanity"): a scenario may name, per key, the actors for whom the action MUST succeed in that state
 * (documented business behaviour). If such a call does not answer 2xx, the valid-body builder or the setup is wrong
 * (or the endpoint regressed); it is reported separately so a broken body can never hide as "flag false + 422".
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

if (! function_exists('f3Key')) {
    /** §6b naming rule: the abilities key of an action route (suffix = path after the record, '' = the record itself). */
    function f3Key(string $method, string $suffix): string
    {
        $method = strtoupper($method);
        $suffix = trim($suffix, '/');
        if ($suffix === '') {
            return match ($method) {
                'PATCH', 'PUT' => 'update',
                'DELETE' => 'delete',
                default => throw new LogicException("F3 harness: {$method} on the record itself has no key"),
            };
        }
        $parts = explode('/', $suffix);
        $segment = str_replace('-', '_', (string) end($parts));

        return $method === 'GET' ? 'view_'.$segment : $segment;
    }

    function f3HasFile(array $body): bool
    {
        foreach ($body as $value) {
            if ($value instanceof UploadedFile || (is_array($value) && f3HasFile($value))) {
                return true;
            }
        }

        return false;
    }

    function f3As(User $actor): void
    {
        app('auth')->forgetGuards();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($actor->fresh());
    }

    /** Setup helper: call an endpoint as $actor and require 2xx (a failure here is a SETUP error, said so). */
    function f3Do(TestCase $t, User $actor, string $method, string $uri, array $body = []): TestResponse
    {
        f3As($actor);
        $response = f3HasFile($body)
            ? $t->withHeaders(['Accept' => 'application/json'])->{strtolower($method)}($uri, $body)
            : $t->json(strtoupper($method), $uri, $body);
        if ($response->status() >= 300) {
            throw new LogicException("F3 SETUP failed: {$method} {$uri} answered {$response->status()}: ".mb_substr((string) $response->getContent(), 0, 300));
        }

        return $response;
    }

    /** A small valid PDF upload (content-sniffed as application/pdf). */
    function f3Pdf(string $name = 'scan.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    /** @return array{0: int, 1: string} status and a short reason (validation keys / message) for failure messages */
    function f3Send(TestCase $t, string $method, string $uri, array $body): array
    {
        $method = strtoupper($method);
        $response = f3HasFile($body)
            ? $t->withHeaders(['Accept' => 'application/json'])->{strtolower($method)}($uri, $body) // multipart
            : $t->json($method, $uri, $body);
        $status = $response->status();
        $reason = '';
        if ($status >= 400) {
            $json = json_decode((string) $response->getContent(), true);
            $errors = is_array($json['errors'] ?? null) ? implode(',', array_keys($json['errors'])) : '';
            $reason = trim(($errors !== '' ? "errors[{$errors}] " : '').mb_substr((string) ($json['message'] ?? ''), 0, 90));
        }

        return [$status, $reason];
    }

    /**
     * Read the abilities of the record as the current actor.
     *
     * @return array{visible: bool, status: int, abilities: mixed, row_abilities: mixed, row_found: bool|null}
     */
    function f3Read(TestCase $t, array $s): array
    {
        $out = ['visible' => false, 'status' => 0, 'abilities' => null, 'row_abilities' => null, 'row_found' => null];
        if (isset($s['show'])) {
            $r = $t->getJson($s['show']);
            $out['status'] = $r->status();
            if ($r->status() !== 200) {
                return $out;
            }
            $out['visible'] = true;
            $out['abilities'] = $r->json('data.abilities');
        }
        if (isset($s['list'])) {
            [$listUri, $match] = $s['list'];
            $r = $t->getJson($listUri);
            $row = null;
            if ($r->status() === 200) {
                foreach ((array) $r->json('data') as $candidate) {
                    if (is_array($candidate) && (is_callable($match) ? $match($candidate) : (($candidate['id'] ?? null) === $match))) {
                        $row = $candidate;
                        break;
                    }
                }
            }
            $out['row_found'] = $row !== null;
            if (! isset($s['show'])) {
                $out['status'] = $row !== null ? 200 : ($r->status() === 200 ? 404 : $r->status());
                $out['visible'] = $row !== null;
                $out['abilities'] = $row['abilities'] ?? null;
            }
            $out['row_abilities'] = $row !== null ? ($row['abilities'] ?? null) : null;
        }

        return $out;
    }

    /**
     * Probe one scenario. Scenario keys:
     *   family, state            labels for messages
     *   base                     record path of the action routes, e.g. "/api/v1/leave-requests/{id}"
     *   show?                    GET endpoint returning the record resource (data.abilities)
     *   list?                    [list uri, row id | callable(array $row): bool] (the row's `abilities`)
     *   actions                  list of [method, suffix, ?callable(): array body]   ('' suffix = the record)
     *   actors                   array<label, User>
     *   ok?                      array<key, list<actor label>>   harness self-check: must answer 2xx in this state
     *   no?                      array<key, list<actor label>>   harness self-check: must NOT answer 2xx in this state
     *
     * @return array{failures: list<string>, sanity: list<string>, probes: int, invisible: list<string>}
     */
    function f3Probe(TestCase $t, array $s): array
    {
        $failures = [];
        $sanity = [];
        $invisible = [];
        $probes = 0;
        $label = "[{$s['family']} / {$s['state']}]";

        $actions = [];
        foreach ($s['actions'] as $a) {
            $method = strtoupper($a[0]);
            $suffix = trim($a[1], '/');
            $actions[] = [
                'key' => f3Key($method, $suffix),
                'method' => $method,
                'uri' => rtrim($s['base'], '/').($suffix === '' ? '' : '/'.$suffix),
                'body' => $a[2] ?? null,
            ];
        }
        $keys = array_values(array_unique(array_column($actions, 'key')));

        foreach ($s['actors'] as $who => $actor) {
            f3As($actor);
            $read = f3Read($t, $s);
            $flags = null;
            if (! $read['visible']) {
                $invisible[] = "{$label} actor={$who} (GET {$read['status']})";
                if (! in_array($read['status'], [403, 404], true)) {
                    $failures[] = "{$label} actor={$who}: GET of the record answered {$read['status']} (expected 200, or 403/404 when not visible)";
                }
            } else {
                $flags = $read['abilities'];
                if (! is_array($flags)) {
                    $failures[] = "{$label} actor={$who}: no `abilities` object on the record resource";
                    $flags = [];
                } else {
                    foreach ($keys as $k) {
                        if (! array_key_exists($k, $flags)) {
                            $failures[] = "{$label} actor={$who} key={$k}: key missing from abilities";
                        } elseif (! is_bool($flags[$k])) {
                            $failures[] = "{$label} actor={$who} key={$k}: value is ".get_debug_type($flags[$k]).', not bool';
                        }
                    }
                }
                if (isset($s['show'], $s['list']) && $read['row_found'] === true && $read['row_abilities'] !== $read['abilities']) {
                    $failures[] = "{$label} actor={$who}: list row abilities ".json_encode($read['row_abilities']).' differ from show abilities '.json_encode($read['abilities']);
                }
            }

            foreach ($actions as $a) {
                $probes++;
                DB::beginTransaction();
                try {
                    f3As($actor);
                    $body = $a['body'] !== null ? ($a['body'])() : [];
                    [$status, $reason] = f3Send($t, $a['method'], $a['uri'], $body);
                } finally {
                    DB::rollBack();
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                }
                $ok = $status >= 200 && $status < 300;
                $where = "{$label} actor={$who} key={$a['key']} ({$a['method']} {$a['uri']})";

                if (in_array($who, $s['ok'][$a['key']] ?? [], true) && ! $ok) {
                    $sanity[] = "{$where}: expected 2xx, got {$status} {$reason}";
                }
                if (in_array($who, $s['no'][$a['key']] ?? [], true) && $ok) {
                    $sanity[] = "{$where}: expected a refusal, got {$status}";
                }

                if ($flags === null) {
                    // Invisible record: no flag exists. Acting on it anyway is reported, not judged here.
                    if ($ok) {
                        $invisible[] = "{$where}: NOT visible but the action answered {$status}";
                    }

                    continue;
                }
                if (! array_key_exists($a['key'], $flags) || ! is_bool($flags[$a['key']])) {
                    continue; // already reported as missing
                }
                $flag = $flags[$a['key']];
                if ($flag && ! $ok) {
                    $failures[] = "{$where}: flag=true but status={$status} {$reason}";
                } elseif (! $flag && $ok) {
                    $failures[] = "{$where}: flag=false but status={$status} (the button is hidden, the hole is open)";
                } elseif (! $flag && ! in_array($status, [403, 404, 409, 422], true)) {
                    $failures[] = "{$where}: flag=false and status={$status} (expected 403/404/409/422) {$reason}";
                }
            }
        }

        return ['failures' => $failures, 'sanity' => $sanity, 'probes' => $probes, 'invisible' => $invisible];
    }

    /** Run several scenarios and assert; prints the counters and invisibility notes to STDERR. */
    function f3Assert(TestCase $t, string $name, array $scenarios, int $minProbes = 1): void
    {
        $failures = [];
        $sanity = [];
        $invisible = [];
        $probes = 0;
        foreach ($scenarios as $s) {
            $r = f3Probe($t, $s);
            array_push($failures, ...$r['failures']);
            array_push($sanity, ...$r['sanity']);
            array_push($invisible, ...$r['invisible']);
            $probes += $r['probes'];
        }
        fwrite(STDERR, "\nF3 {$name}: ".count($scenarios)." scenarios, {$probes} actor×action probes, ".count($failures).' contract failures, '.count($sanity)." harness self-check failures\n");
        if ($invisible !== []) {
            fwrite(STDERR, '  not visible: '.implode("\n  not visible: ", $invisible)."\n");
        }

        $cap = fn (array $lines): string => implode("\n", array_slice($lines, 0, 80)).(count($lines) > 80 ? "\n… and ".(count($lines) - 80).' more' : '');
        expect($probes)->toBeGreaterThanOrEqual($minProbes, "F3 {$name}: too few probes")
            ->and($sanity)->toBe([], "F3 {$name}: harness self-check (valid body / setup) failed:\n".$cap($sanity))
            ->and($failures)->toBe([], "F3 {$name}: flag ⇔ endpoint contract broken:\n".$cap($failures));
    }
}
