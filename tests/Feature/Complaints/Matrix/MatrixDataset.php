<?php

declare(strict_types=1);

/*
| The Phase 5 visibility matrix (docs/PHASE_5_PLAN.md §1–§2), written as a LITERAL table on purpose: it is the
| specification the code is tested against, so it must not be derived from the same logic as ComplaintVisibility.
| Worker 4. Prefixed `cmx`.
|
| Access kinds:
|   H  hidden: 404 on every endpoint, absent from every list, count, dashboard and notification (U1, U4, A22)
|   S  complainant view: own complaint, status, level, role label, shared messages, closing note, own attachments
|   V  handler view: everything, incl. the complainant's identity, internal messages, attachments, the access log
|   D  disclosed view (closed + the handler disclosed to this person): status + closing note only
|   -  the viewer is the same person as another row in this scenario (e.g. the CF accused IS the complainant's manager)
|
| Levels: N normal (accused = a colleague in another department), C confidential chosen (same accused),
|         CF confidential forced (accused = the complainant's manager), VC very confidential chosen (colleague),
|         VF very confidential forced (accused = an HR staff member), DF very confidential forced (accused = the
|         Deputy CEO, Phase 9), CA ceo_accused (accused = the CEO → the Deputy CEO alone, V2).
| Rows (Phase 9 roles): hr and hr2 are two hr-role holders (Administration & HR is one role), director = the Admin &
|         HR director (also hr). The auditor and owner rows were removed with those roles.
| States: open (N: not yet forwarded), forwarded (N only: the manager forwarded it to HR),
|         escalated (N, C, CF: overdue, escalated to the Admin & HR director), closed, disclosed (closed + disclosed
|         to the accused).
*/

if (! function_exists('cmxViewers')) {
    /** @return list<string> every matrix row */
    function cmxViewers(): array
    {
        return [
            'complainant', 'accused', 'complainant_manager', 'accused_manager', 'colleague',
            'hr', 'hr2', 'director', 'ceo', 'deputy_ceo', 'ceo_delegate', 'system_admin',
        ];
    }

    /** @return list<string> */
    function cmxLevels(): array
    {
        return ['N', 'C', 'CF', 'VC', 'VF', 'DF', 'CA'];
    }

    /** @return list<string> the states that exist for a level */
    function cmxStates(string $level): array
    {
        return match ($level) {
            'N' => ['open', 'forwarded', 'escalated', 'closed', 'disclosed'],
            'C', 'CF' => ['open', 'escalated', 'closed', 'disclosed'],
            default => ['open', 'closed', 'disclosed'],
        };
    }

    /**
     * Expected access, per level → viewer → state. Each value is cited in the comment of its row.
     *
     * @return array<string, array<string, array<string, string>>>
     */
    function cmxExpectations(): array
    {
        $all = fn (string $kind, string $level): array => array_fill_keys(cmxStates($level), $kind);
        $hidden = fn (string $level): array => $all('H', $level);
        // The accused: hidden everywhere until the handler discloses after closing (U1, [R2], plan §2).
        $accused = fn (string $level): array => [...$hidden($level), 'disclosed' => 'D'];

        return [
            'N' => [
                'complainant' => $all('S', 'N'),                              // U3, CP3
                'accused' => $accused('N'),                                   // U1
                // [L] normal: first the department manager; a forward or the escalation moves it to HR
                // and the manager loses it at once (plan §1: earlier handlers lose access).
                'complainant_manager' => ['open' => 'V', 'forwarded' => 'H', 'escalated' => 'H', 'closed' => 'V', 'disclosed' => 'V'],
                'accused_manager' => $hidden('N'),                            // A27
                'colleague' => $hidden('N'),                                  // default deny
                // [L] "تمر أولاً بمدير القسم ثم الإدارة": HR only after a forward or the escalation (A3).
                'hr' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'hr2' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'director' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'ceo' => $hidden('N'),                                        // [L] normal: never reaches the CEO, not even counts
                'deputy_ceo' => $hidden('N'),
                'ceo_delegate' => $hidden('N'),
                'system_admin' => $hidden('N'),                               // [R6], A15
            ],
            'C' => [
                'complainant' => $all('S', 'C'),
                'accused' => $accused('C'),
                'complainant_manager' => $hidden('C'),                        // [L] confidential: never the manager or the department
                'accused_manager' => $hidden('C'),
                'colleague' => $hidden('C'),
                'hr' => $all('V', 'C'),                                       // [L] confidential → Administration & HR (the hr role)
                'hr2' => $all('V', 'C'),
                'director' => $all('V', 'C'),
                'ceo' => $hidden('C'),                                        // A12
                'deputy_ceo' => $hidden('C'),
                'ceo_delegate' => $hidden('C'),
                'system_admin' => $hidden('C'),
            ],
            'CF' => [
                'complainant' => $all('S', 'CF'),
                'accused' => $accused('CF'),                                  // [R2]: the manager never knows, unless disclosed
                'complainant_manager' => array_fill_keys(cmxStates('CF'), '-'), // same person as the accused
                'accused_manager' => $hidden('CF'),                           // disclosure to the manager's manager: separate test
                'colleague' => $hidden('CF'),                                 // [L] "هو أو قسمه"
                'hr' => $all('V', 'CF'),
                'hr2' => $all('V', 'CF'),
                'director' => $all('V', 'CF'),
                'ceo' => $hidden('CF'),
                'deputy_ceo' => $hidden('CF'),
                'ceo_delegate' => $hidden('CF'),
                'system_admin' => $hidden('CF'),
            ],
            'VC' => [
                'complainant' => $all('S', 'VC'),
                'accused' => $accused('VC'),
                'complainant_manager' => $hidden('VC'),
                'accused_manager' => $hidden('VC'),
                'colleague' => $hidden('VC'),
                'hr' => $hidden('VC'),                                        // [L] "لا تمر بالإدارة أو الموارد البشرية ولا تراهما", A13
                'hr2' => $hidden('VC'),
                'director' => $hidden('VC'),
                'ceo' => $all('V', 'VC'),                                     // [L] the CEO alone
                'deputy_ceo' => $hidden('VC'),                                // [R4], A10: only through a recorded delegation
                'ceo_delegate' => $all('V', 'VC'),                            // [R4] recorded delegation, active
                'system_admin' => $hidden('VC'),
            ],
            'VF' => [
                'complainant' => $all('S', 'VF'),
                'accused' => $accused('VF'),                                  // an HR staff member
                'complainant_manager' => $hidden('VF'),
                'accused_manager' => $hidden('VF'),                           // the HR department's manager
                'colleague' => $hidden('VF'),
                'hr' => $hidden('VF'),                                        // [R1]
                'hr2' => $hidden('VF'),
                'director' => $hidden('VF'),
                'ceo' => $all('V', 'VF'),
                'deputy_ceo' => $hidden('VF'),
                'ceo_delegate' => $all('V', 'VF'),
                'system_admin' => $hidden('VF'),
            ],
            'DF' => [
                // Phase 9 (owner): a complaint against the Deputy CEO → forced very confidential → the CEO handles it;
                // the Deputy CEO is a party and never sees it (also not in the oversight log or the counts: rules test).
                'complainant' => $all('S', 'DF'),
                'accused' => $accused('DF'),                                  // the Deputy CEO
                'complainant_manager' => $hidden('DF'),
                'accused_manager' => array_fill_keys(cmxStates('DF'), '-'),   // the CEO runs the Executive office: the ceo row
                'colleague' => $hidden('DF'),
                'hr' => $hidden('DF'),
                'hr2' => $hidden('DF'),
                'director' => $hidden('DF'),
                'ceo' => $all('V', 'DF'),
                'deputy_ceo' => array_fill_keys(cmxStates('DF'), '-'),        // same person as the accused
                'ceo_delegate' => $hidden('DF'),                              // V20: a cross-check is never delegated
                'system_admin' => $hidden('DF'),
            ],
            'CA' => [
                'complainant' => $all('S', 'CA'),
                'accused' => $accused('CA'),                                  // the CEO
                'complainant_manager' => $hidden('CA'),
                'accused_manager' => $hidden('CA'),                           // nobody manages the CEO; kept for completeness
                'colleague' => $hidden('CA'),
                'hr' => $hidden('CA'),                                        // V2: outside the HR path
                'hr2' => $hidden('CA'),
                'director' => $hidden('CA'),
                'ceo' => array_fill_keys(cmxStates('CA'), '-'),               // same person as the accused
                'deputy_ceo' => $all('V', 'CA'),                              // V2: the Deputy CEO alone
                'ceo_delegate' => $hidden('CA'),                              // a CEO delegate never sees complaints against the CEO
                'system_admin' => $hidden('CA'),
            ],
        ];
    }

    /**
     * Pest dataset: one case per (level, state, viewer) with its expected access. Rows marked '-' are skipped.
     *
     * @return array<string, array{string, string, string, string}>
     */
    function cmxCases(): array
    {
        $cases = [];

        foreach (cmxExpectations() as $level => $viewers) {
            foreach ($viewers as $viewer => $states) {
                foreach ($states as $state => $access) {
                    if ($access !== '-') {
                        $cases["{$level} {$state} {$viewer} → {$access}"] = [$level, $state, $viewer, $access];
                    }
                }
            }
        }

        return $cases;
    }
}
