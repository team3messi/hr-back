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
|         VF very confidential forced (accused = an HR staff member), OW owner channel (accused = the CEO).
| States: open (N: not yet forwarded), forwarded (N only: the manager forwarded it to Administration),
|         escalated (N, C, CF: overdue, escalated to the Admin & HR director), closed, disclosed (closed + disclosed
|         to the accused).
*/

if (! function_exists('cmxViewers')) {
    /** @return list<string> every matrix row */
    function cmxViewers(): array
    {
        return [
            'complainant', 'accused', 'complainant_manager', 'accused_manager', 'colleague',
            'hr', 'administration', 'director', 'ceo', 'deputy_ceo', 'ceo_delegate',
            'auditor', 'system_admin', 'owner', 'owner_delegate',
        ];
    }

    /** @return list<string> */
    function cmxLevels(): array
    {
        return ['N', 'C', 'CF', 'VC', 'VF', 'OW'];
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
                // [L] normal: first the department manager; a forward or the escalation moves it to Administration
                // and the manager loses it at once (plan §1: earlier handlers lose access).
                'complainant_manager' => ['open' => 'V', 'forwarded' => 'H', 'escalated' => 'H', 'closed' => 'V', 'disclosed' => 'V'],
                'accused_manager' => $hidden('N'),                            // A27
                'colleague' => $hidden('N'),                                  // default deny
                // [L] "تمر أولاً بمدير القسم ثم الإدارة": Administration only after a forward or the escalation (A3).
                'hr' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'administration' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'director' => ['open' => 'H', 'forwarded' => 'V', 'escalated' => 'V', 'closed' => 'H', 'disclosed' => 'H'],
                'ceo' => $hidden('N'),                                        // [L] normal: never reaches the CEO, not even counts
                'deputy_ceo' => $hidden('N'),
                'ceo_delegate' => $hidden('N'),
                'auditor' => $hidden('N'),                                    // counts only (overdue), tested in the stats tests
                'system_admin' => $hidden('N'),                               // [R6], A15
                'owner' => $hidden('N'),                                      // A14 (access-log metadata only, separate test)
                'owner_delegate' => $hidden('N'),
            ],
            'C' => [
                'complainant' => $all('S', 'C'),
                'accused' => $accused('C'),
                'complainant_manager' => $hidden('C'),                        // [L] confidential: never the manager or the department
                'accused_manager' => $hidden('C'),
                'colleague' => $hidden('C'),
                'hr' => $all('V', 'C'),                                       // [L] confidential → Administration & HR
                'administration' => $all('V', 'C'),
                'director' => $all('V', 'C'),
                'ceo' => $hidden('C'),                                        // A12
                'deputy_ceo' => $hidden('C'),
                'ceo_delegate' => $hidden('C'),
                'auditor' => $hidden('C'),
                'system_admin' => $hidden('C'),
                'owner' => $hidden('C'),
                'owner_delegate' => $hidden('C'),
            ],
            'CF' => [
                'complainant' => $all('S', 'CF'),
                'accused' => $accused('CF'),                                  // [R2]: the manager never knows, unless disclosed
                'complainant_manager' => array_fill_keys(cmxStates('CF'), '-'), // same person as the accused
                'accused_manager' => $hidden('CF'),                           // disclosure to the manager's manager: separate test
                'colleague' => $hidden('CF'),                                 // [L] "هو أو قسمه"
                'hr' => $all('V', 'CF'),
                'administration' => $all('V', 'CF'),
                'director' => $all('V', 'CF'),
                'ceo' => $hidden('CF'),
                'deputy_ceo' => $hidden('CF'),
                'ceo_delegate' => $hidden('CF'),
                'auditor' => $hidden('CF'),
                'system_admin' => $hidden('CF'),
                'owner' => $hidden('CF'),
                'owner_delegate' => $hidden('CF'),
            ],
            'VC' => [
                'complainant' => $all('S', 'VC'),
                'accused' => $accused('VC'),
                'complainant_manager' => $hidden('VC'),
                'accused_manager' => $hidden('VC'),
                'colleague' => $hidden('VC'),
                'hr' => $hidden('VC'),                                        // [L] "لا تمر بالإدارة أو الموارد البشرية ولا تراهما", A13
                'administration' => $hidden('VC'),
                'director' => $hidden('VC'),
                'ceo' => $all('V', 'VC'),                                     // [L] the CEO alone
                'deputy_ceo' => $hidden('VC'),                                // [R4], A10: only through a recorded delegation
                'ceo_delegate' => $all('V', 'VC'),                            // [R4] recorded delegation, active
                'auditor' => $hidden('VC'),
                'system_admin' => $hidden('VC'),
                'owner' => $hidden('VC'),
                'owner_delegate' => $hidden('VC'),
            ],
            'VF' => [
                'complainant' => $all('S', 'VF'),
                'accused' => $accused('VF'),                                  // an HR staff member
                'complainant_manager' => $hidden('VF'),
                'accused_manager' => $hidden('VF'),                           // the HR department's manager
                'colleague' => $hidden('VF'),
                'hr' => $hidden('VF'),                                        // [R1]
                'administration' => $hidden('VF'),
                'director' => $hidden('VF'),
                'ceo' => $all('V', 'VF'),
                'deputy_ceo' => $hidden('VF'),
                'ceo_delegate' => $all('V', 'VF'),
                'auditor' => $hidden('VF'),
                'system_admin' => $hidden('VF'),
                'owner' => $hidden('VF'),
                'owner_delegate' => $hidden('VF'),
            ],
            'OW' => [
                'complainant' => $all('S', 'OW'),
                'accused' => $accused('OW'),                                  // the CEO
                'complainant_manager' => $hidden('OW'),
                'accused_manager' => $hidden('OW'),                           // nobody manages the CEO; kept for completeness
                'colleague' => $hidden('OW'),
                'hr' => $hidden('OW'),                                        // [R8] outside the Admin/HR path
                'administration' => $hidden('OW'),
                'director' => $hidden('OW'),
                'ceo' => array_fill_keys(cmxStates('OW'), '-'),               // same person as the accused
                'deputy_ceo' => $hidden('OW'),
                'ceo_delegate' => $hidden('OW'),                              // a CEO delegate never sees complaints against the CEO
                'auditor' => $hidden('OW'),
                'system_admin' => $hidden('OW'),
                'owner' => $all('V', 'OW'),                                   // [R8]
                'owner_delegate' => $all('V', 'OW'),                          // [R8] recorded independent channel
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
