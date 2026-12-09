<?php

namespace App\Services\SoilReport;

/**
 * The "क्या करना है?" / "What to do?" block at the top of the report: four plain questions answered
 * from the report's own sections, and the same answers as short text to read aloud. Builds no new
 * finding, task or quantity.
 */
final class SoilReportSummary
{
    private const MAX_PROBLEMS = 3;

    private const MAX_TASKS = 4;

    /**
     * @param  array<string, array<string, mixed>>  $sections  SoilReportSections
     * @param  array<int, array<string, mixed>>  $treatments  presented treatment cards keyed by id
     * @return array<string, mixed>
     */
    public function build(array $sections, array $treatments): array
    {
        $findings = $sections['problems']['findings'];
        $limited = $sections['basis']['basis'] === 'limited';
        $tasks = $this->tasks($treatments);
        $care = $this->takeCare($sections, $treatments);
        $status = $this->status($findings, $limited);
        $problems = array_map(fn (array $finding): array => ['soil_problem_id' => $finding['soil_problem_id'], 'name' => $finding['name'],
            'evidence' => $finding['evidence'], 'evidence_label' => $finding['evidence_label'], 'light' => $finding['light']],
            array_slice($findings, 0, self::MAX_PROBLEMS));
        $shownTasks = array_slice($tasks, 0, self::MAX_TASKS);

        return [
            'title' => SoilReportText::lang('soil_report.summary.title'),
            'questions' => [
                $this->question('soil_status', [
                    'light' => $status,
                    'status_label' => SoilReportText::lang("soil_report.summary.status.$status"),
                    'basis_sentence' => $sections['basis']['sentence'],
                    'note' => $status === 'green' ? SoilReportText::lang('soil_report.summary.not_a_guarantee') : null,
                ]),
                $this->question('problems', [
                    'items' => $problems,
                    'more_count' => max(0, count($findings) - self::MAX_PROBLEMS),
                    'empty_text' => $findings !== [] ? null : SoilReportText::lang($limited ? 'soil_report.summary.no_evidence' : 'soil_report.summary.no_problems'),
                ]),
                $this->question('what_when', [
                    'tasks' => $shownTasks,
                    'more_count' => max(0, count($tasks) - self::MAX_TASKS),
                    'empty_text' => $tasks !== [] ? null : SoilReportText::lang($limited ? 'soil_report.summary.assess_first' : 'soil_report.summary.no_tasks'),
                ]),
                $this->question('take_care', ['lines' => $care]),
            ],
            'listen_text' => $this->listenText($status, $problems, $shownTasks, $care),
        ];
    }

    /**
     * Grey: nothing to go on. Green: no problem found. Red: a lab-confirmed problem of high or
     * critical priority. Yellow: anything else.
     *
     * @param  list<array<string, mixed>>  $findings
     */
    private function status(array $findings, bool $limited): string
    {
        return match (true) {
            $limited => 'grey',
            $findings === [] => 'green',
            collect($findings)->contains(fn (array $finding): bool => $finding['evidence'] === 'lab_supported'
                && in_array($finding['priority'], SoilReportSections::URGENT_PRIORITIES, true)) => 'red',
            default => 'yellow',
        };
    }

    /**
     * Treatments to do now: each recommended treatment once (not the ones waiting for a soil test),
     * by plan column, then day count, then the order of the problem it is described under.
     *
     * @param  array<int, array<string, mixed>>  $treatments
     * @return list<array<string, mixed>>
     */
    private function tasks(array $treatments): array
    {
        $columns = array_flip(array_keys(SoilReportTiming::COLUMNS));
        $tasks = array_values(array_filter($treatments, fn (array $treatment): bool => ! $treatment['conditional']));
        usort($tasks, fn (array $first, array $second): int => [$columns[$first['plan_key']], (int) $first['timing']['application_days'], $first['owner_finding_index']]
            <=> [$columns[$second['plan_key']], (int) $second['timing']['application_days'], $second['owner_finding_index']]);

        return array_map(fn (array $treatment): array => ['treatment_id' => $treatment['treatment_id'], 'name' => $treatment['name'],
            'timing_label' => $treatment['timing_label'], 'for_label' => $treatment['for_problems_label']], $tasks);
    }

    /**
     * The lines that apply: the fertilizer warning (or "update the report" for an old report),
     * treatments that wait for a soil test, treatments to ask an expert about, and an old soil test.
     *
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<int, array<string, mixed>>  $treatments
     * @return list<array<string, string>>
     */
    private function takeCare(array $sections, array $treatments): array
    {
        $fertilizer = $sections['fertilizer'];
        $conditional = array_column(array_filter($treatments, fn (array $treatment): bool => $treatment['conditional']), 'name');
        $expert = array_column(array_filter($treatments, fn (array $treatment): bool => ! $treatment['conditional'] && $treatment['requires_expert_review']), 'name');
        $test = $sections['header']['soil_test'];
        $lines = array_values(array_filter([
            $fertilizer['update_report'] ? $fertilizer['empty_state'] : ($fertilizer['warning']['text'] ?? null),
            $conditional === [] ? null : $this->namesLine('soil_report.summary.care.after_soil_test', $conditional),
            $expert === [] ? null : $this->namesLine('soil_report.summary.care.ask_expert', $expert),
            $test === null || ! $test['is_old'] ? null : SoilReportText::lang('soil_report.summary.care.old_test',
                fn (string $locale): array => ['date' => $test['date_label'][$locale], 'age' => $test['age_label'][$locale]]),
        ]));

        return $lines !== [] ? $lines : [SoilReportText::lang('soil_report.summary.care.keep_testing')];
    }

    /**
     * @param  list<array<string, ?string>>  $names
     * @return array<string, string>
     */
    private function namesLine(string $key, array $names): array
    {
        return SoilReportText::lang($key, fn (string $locale): array => ['names' => SoilReportText::join($names)[$locale]]);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function question(string $key, array $answer): array
    {
        return ['key' => $key, 'question' => SoilReportText::lang("soil_report.summary.questions.$key"), 'answer' => $answer];
    }

    /**
     * The four answers as short spoken text, e.g. "Needs some care. Soil Compaction. 1. Before sowing: Deep ploughing.",
     * each sentence ended with the language's own full stop.
     *
     * @param  list<array<string, mixed>>  $problems
     * @param  list<array<string, mixed>>  $tasks
     * @param  list<array<string, string>>  $care
     * @return array<string, string>
     */
    private function listenText(string $status, array $problems, array $tasks, array $care): array
    {
        return SoilReportText::each(function (string $locale) use ($status, $problems, $tasks, $care): string {
            $stop = __('soil_report.summary.full_stop', [], $locale);

            return implode(' ', array_filter([
                __("soil_report.summary.status.$status", [], $locale).$stop,
                $problems === [] ? null : SoilReportText::join(array_column($problems, 'name'))[$locale].$stop,
                ...array_map(fn (array $task, int $index): string => ($index + 1).'. '.$task['timing_label'][$locale].': '.$task['name'][$locale].$stop,
                    $tasks, array_keys($tasks)),
                ...array_column($care, $locale),
            ]));
        });
    }
}
