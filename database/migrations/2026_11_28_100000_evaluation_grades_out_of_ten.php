<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V46: evaluation grades are out of 10 (they were 1–5). Every stored grade is doubled (4 of 5 becomes 8 of 10), the
 * check constraint widens to 1–10, and the frozen year-end summaries (overall grade and average, and each criterion's
 * average and grade) are doubled too, so old and new numbers mean the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE employee_evaluation_scores DROP CONSTRAINT IF EXISTS employee_evaluation_scores_grade');
        DB::table('employee_evaluation_scores')->update(['grade' => DB::raw('grade * 2')]);
        DB::unprepared('ALTER TABLE employee_evaluation_scores ADD CONSTRAINT employee_evaluation_scores_grade CHECK (grade BETWEEN 1 AND 10)');

        DB::table('annual_evaluation_summaries')->orderBy('id')->each(function (object $row): void {
            $criteria = json_decode((string) $row->criteria_averages, true);

            if (is_array($criteria)) {
                $criteria = array_map(function (mixed $c): mixed {
                    if (! is_array($c)) {
                        return $c;
                    }

                    if (isset($c['average']) && is_numeric($c['average'])) {
                        $c['average'] = round((float) $c['average'] * 2, 2);
                    }

                    if (isset($c['grade']) && is_numeric($c['grade'])) {
                        $c['grade'] = (int) $c['grade'] * 2;
                    }

                    return $c;
                }, $criteria);
            }

            DB::table('annual_evaluation_summaries')->where('id', $row->id)->update([
                'criteria_averages' => json_encode($criteria, JSON_UNESCAPED_UNICODE),
                'overall_average' => $row->overall_average === null ? null : round((float) $row->overall_average * 2, 2),
                'overall_grade' => $row->overall_grade === null ? null : (int) $row->overall_grade * 2,
            ]);
        });
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE employee_evaluation_scores DROP CONSTRAINT IF EXISTS employee_evaluation_scores_grade');
        DB::table('employee_evaluation_scores')->update(['grade' => DB::raw('GREATEST(1, CEIL(grade / 2.0))')]);
        DB::unprepared('ALTER TABLE employee_evaluation_scores ADD CONSTRAINT employee_evaluation_scores_grade CHECK (grade BETWEEN 1 AND 5)');

        DB::table('annual_evaluation_summaries')->orderBy('id')->each(function (object $row): void {
            $criteria = json_decode((string) $row->criteria_averages, true);

            if (is_array($criteria)) {
                $criteria = array_map(function (mixed $c): mixed {
                    if (! is_array($c)) {
                        return $c;
                    }

                    if (isset($c['average']) && is_numeric($c['average'])) {
                        $c['average'] = round((float) $c['average'] / 2, 2);
                    }

                    if (isset($c['grade']) && is_numeric($c['grade'])) {
                        $c['grade'] = max(1, (int) ceil((int) $c['grade'] / 2));
                    }

                    return $c;
                }, $criteria);
            }

            DB::table('annual_evaluation_summaries')->where('id', $row->id)->update([
                'criteria_averages' => json_encode($criteria, JSON_UNESCAPED_UNICODE),
                'overall_average' => $row->overall_average === null ? null : round((float) $row->overall_average / 2, 2),
                'overall_grade' => $row->overall_grade === null ? null : max(1, (int) ceil((int) $row->overall_grade / 2)),
            ]);
        });
    }
};
