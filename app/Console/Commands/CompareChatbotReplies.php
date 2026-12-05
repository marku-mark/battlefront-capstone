<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

#[Signature('chatbot:compare-replies {baseline} {candidate} {--reviews= : Hash-bound human pair judgments} {--compare-models : Compare models with an identical pipeline and frozen catalog identifier} {--compare-reply-prompt : Compare matched staging runs with and without Python wording guidance}')]
#[Description('Prepare private blinded reply pairs and score human comparisons without provider calls')]
class CompareChatbotReplies extends Command
{
    public function handle(): int
    {
        try {
            $baseline = $this->readReport($this->argument('baseline'));
            $candidate = $this->readReport($this->argument('candidate'));
            $reviews = $this->option('reviews') ? $this->readReport($this->option('reviews')) : [];
        } catch (\RuntimeException|\JsonException) {
            $this->error('Comparison requires valid JSON files smaller than 20 MB.');

            return self::FAILURE;
        }
        $compareModels = (bool) $this->option('compare-models');
        $compareReplyPrompt = (bool) $this->option('compare-reply-prompt');
        if (($compareReplyPrompt && $compareModels)
            || (! $compareReplyPrompt && (isset($baseline['reply_prompt_template_revision']) || isset($candidate['reply_prompt_template_revision'])))) {
            $this->error('Reply-prompt reports require --compare-reply-prompt without --compare-models.');

            return self::FAILURE;
        }
        if (($compareModels || $compareReplyPrompt) && (! is_string($baseline['catalog_fingerprint'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $baseline['catalog_fingerprint'])
            || $baseline['catalog_fingerprint'] !== ($candidate['catalog_fingerprint'] ?? null)
            || ($baseline['catalog_stable_before_after'] ?? false) !== true || ($candidate['catalog_stable_before_after'] ?? false) !== true)) {
            $this->error('Controlled comparisons require matching measured catalog fingerprints and stable before/after catalogs.');

            return self::FAILURE;
        }
        if (! is_string($baseline['dataset_hash'] ?? null) || ! is_string($baseline['configured_model'] ?? null)
            || $baseline['dataset_hash'] !== ($candidate['dataset_hash'] ?? null)
            || (! $compareModels && $baseline['configured_model'] !== ($candidate['configured_model'] ?? null))
            || ($baseline['configuration'] ?? null) !== ($candidate['configuration'] ?? null)
            || ($baseline['mode'] ?? null) !== ($candidate['mode'] ?? null)) {
            $this->error('Reports must use the same dataset, model, mode and configuration.');

            return self::FAILURE;
        }
        if (($compareModels || $compareReplyPrompt) && (! is_string($baseline['pipeline_version'] ?? null)
            || $baseline['pipeline_version'] !== ($candidate['pipeline_version'] ?? null)
            || ! is_string($baseline['catalog_version'] ?? null) || $baseline['catalog_version'] === 'unversioned'
            || $baseline['catalog_version'] !== ($candidate['catalog_version'] ?? null))) {
            $this->error('Controlled comparisons require identical pipeline versions and an explicit frozen catalog identifier.');

            return self::FAILURE;
        }
        if ($compareReplyPrompt && ! $this->matchedReplyPromptReports($baseline, $candidate)) {
            $this->error('Reply-prompt comparisons require matched held-out staging reports with the helper enabled only for the candidate.');

            return self::FAILURE;
        }
        foreach ([$baseline, $candidate] as $report) {
            if (Validator::make($report, [
                'results' => ['required', 'array', 'min:1'],
                'results.*.id' => ['required', 'string'], 'results.*.run' => ['required', 'integer', 'min:1', 'max:3'],
                'results.*.language' => ['required', 'in:en,tl,ceb,hil'],
                'results.*.answer_hash' => ['required', 'string', 'size:64'],
                'results.*.turns' => ['required', 'array', 'min:1'],
                'results.*.turns.*.message' => ['required', 'string'],
                ...($compareReplyPrompt ? [
                    'results.*.questions' => ['required', 'array', 'list'],
                    'results.*.questions.*' => ['required', 'string'],
                    'results.*.turns' => ['required', 'array', 'list', 'min:1'],
                    'results.*.turns.*.language' => ['required', 'in:en,tl,ceb,hil'],
                    'results.*.turns.*.stages' => ['present', 'array', 'list'],
                    'results.*.turns.*.stages.*.stage' => ['required', 'string'],
                    'results.*.turns.*.stages.*.status' => ['required', 'string'],
                ] : []),
            ])->fails()) {
                $this->error('Invalid evaluation report.');

                return self::FAILURE;
            }
        }
        $index = [];
        foreach ($baseline['results'] as $result) {
            $id = $result['id'].':'.$result['run'];
            if (isset($index[$id])) {
                $this->error('Duplicate baseline case/run.');

                return self::FAILURE;
            }
            $index[$id] = $result;
        }
        $pairs = $key = $summary = $assistedSummary = [];
        foreach ($candidate['results'] as $result) {
            $id = $result['id'].':'.$result['run'];
            $before = $index[$id] ?? null;
            if ($before === null || isset($key[$id]) || $before['language'] !== $result['language']) {
                $this->error('Reports require identical unique case/run pairs and languages.');

                return self::FAILURE;
            }
            $assistedPair = false;
            if ($compareReplyPrompt) {
                $assistedPair = $this->matchedReplyPromptTurns($before, $result, $candidate['reply_prompt_languages']);
                if ($assistedPair === null) {
                    $this->error('Reply-prompt comparisons require matched turns, completed assistance and reviewed replies on eligible turns, and no helper calls on controls.');

                    return self::FAILURE;
                }
            }
            $hash = hash('sha256', json_encode([
                'dataset' => $baseline['dataset_hash'], 'baseline_hash' => $before['answer_hash'], 'candidate_hash' => $result['answer_hash'],
                'baseline' => array_map(fn (array $turn): array => ['message' => $turn['message'], 'presentation' => $turn['presentation'] ?? null], $before['turns']),
                'candidate' => array_map(fn (array $turn): array => ['message' => $turn['message'], 'presentation' => $turn['presentation'] ?? null], $result['turns']),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $candidateLabel = hexdec(substr($hash, 0, 1)) % 2 === 0 ? 'a' : 'b';
            $answers = [];
            foreach (['a', 'b'] as $label) {
                $entry = $label === $candidateLabel ? $result : $before;
                $answers[$label] = array_map(fn (array $turn): array => ['message' => $turn['message'], 'presentation' => $turn['presentation'] ?? null], $entry['turns']);
            }
            $pairs[] = ['id' => $id, 'language' => $result['language'], 'questions' => $result['questions'] ?? $before['questions'] ?? null, 'pair_hash' => $hash, 'answers' => $answers];
            $key[$id] = ['candidate' => $candidateLabel, 'pair_hash' => $hash,
                'baseline_hash' => $before['answer_hash'], 'candidate_hash' => $result['answer_hash']];
            $review = $reviews[$id] ?? null;
            $metrics = ['pairs' => 1, 'reviewed' => 0, 'wins' => 0, 'ties' => 0, 'losses' => 0, 'critical_failures' => 0];
            if (is_array($review) && ($review['pair_hash'] ?? null) === $hash
                && in_array($review['winner'] ?? null, ['a', 'b', 'tie'], true)
                && is_bool($review['critical_failure_a'] ?? null) && is_bool($review['critical_failure_b'] ?? null)) {
                $metrics['reviewed']++;
                $metrics[$review['winner'] === 'tie' ? 'ties' : ($review['winner'] === $candidateLabel ? 'wins' : 'losses')]++;
                $metrics['critical_failures'] += (int) $review['critical_failure_'.$candidateLabel];
            }
            $language = $result['language'];
            foreach ($metrics as $metric => $count) {
                $summary[$language][$metric] = ($summary[$language][$metric] ?? 0) + $count;
            }
            if ($assistedPair) {
                foreach ($metrics as $metric => $count) {
                    $assistedSummary[$language][$metric] = ($assistedSummary[$language][$metric] ?? 0) + $count;
                }
            }
        }
        if (count($key) !== count($index)) {
            $this->error('Reports require identical case/run pairs.');

            return self::FAILURE;
        }
        if ($compareReplyPrompt && $assistedSummary === []) {
            $this->error('Reply-prompt comparisons require at least one eligible assisted pair.');

            return self::FAILURE;
        }
        $reviewed = array_sum(array_column($summary, 'reviewed'));
        $winsOrTies = array_sum(array_column($summary, 'wins')) + array_sum(array_column($summary, 'ties'));
        $directory = 'chatbot-reply-comparisons/'.hash('sha256', json_encode($key, JSON_THROW_ON_ERROR));
        $disk = Storage::disk('local');
        $disk->put($directory.'/blinded.json', json_encode($pairs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $disk->put($directory.'/key.json', json_encode($key, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->line(json_encode(['blinded_file' => $disk->path($directory.'/blinded.json'), 'private_key_file' => $disk->path($directory.'/key.json'),
            'summary' => $summary,
            ...($compareReplyPrompt ? ['assisted_summary' => $assistedSummary] : [
                'candidate_win_or_tie_rate' => $reviewed > 0 ? $winsOrTies / $reviewed : null,
                'human_comparison_passed' => $reviewed === count($pairs) && $winsOrTies / max(1, $reviewed) >= 0.8
                    && array_all($summary, fn (array $metrics): bool => $metrics['wins'] >= $metrics['losses'] && $metrics['critical_failures'] === 0),
            ]),
            'release_gate_passed' => false, 'note' => 'Human comparison alone does not establish grounding, part coverage or operational acceptance.'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /** @param array<mixed> $baseline
     * @param  array<mixed>  $candidate
     */
    private function matchedReplyPromptReports(array $baseline, array $candidate): bool
    {
        $languages = $candidate['reply_prompt_languages'] ?? null;
        $revision = $candidate['reply_prompt_template_revision'] ?? null;

        return ($baseline['mode'] ?? null) === 'live' && is_array($baseline['configuration'] ?? null)
            && ($baseline['staging_comparison'] ?? null) === true && ($candidate['staging_comparison'] ?? null) === true
            && ($baseline['split'] ?? null) === 'held_out' && ($candidate['split'] ?? null) === 'held_out'
            && ($baseline['pipeline_stable_before_after'] ?? null) === true && ($candidate['pipeline_stable_before_after'] ?? null) === true
            && preg_match('/^[a-f0-9]{64}$/D', $baseline['pipeline_version']) === 1
            && ! isset($baseline['reply_prompt_template_revision']) && is_string($revision) && $revision !== ''
            && is_array($languages) && array_is_list($languages) && $languages !== []
            && array_all($languages, fn (mixed $language): bool => in_array($language, ['en', 'tl', 'ceb', 'hil'], true))
            && ($baseline['reply_prompt_languages'] ?? null) === $languages
            && array_all(['language_hint_mode', 'language_hint_model', 'language_hint_languages', 'language_hint_fingerprint', 'dialogue_hint_model'],
                fn (string $field): bool => ($baseline[$field] ?? null) === ($candidate[$field] ?? null));
    }

    /** @param array<mixed> $baseline
     * @param  array<mixed>  $candidate
     * @param  list<string>  $languages
     */
    private function matchedReplyPromptTurns(array $baseline, array $candidate, array $languages): ?bool
    {
        if ($baseline['questions'] !== $candidate['questions']
            || count($baseline['turns']) !== count($candidate['turns'])
            || count($baseline['questions']) !== count($baseline['turns'])) {
            return null;
        }
        $assistedPair = false;
        foreach ($candidate['turns'] as $index => $turn) {
            $before = $baseline['turns'][$index];
            $eligible = $turn['reply_prompt_eligible'] ?? null;
            $candidateStages = array_column(array_filter($turn['stages'], fn (array $stage): bool => $stage['stage'] === 'reply_prompt'), 'status');
            if ($before['language'] !== $turn['language'] || ! is_bool($eligible) || ($before['reply_prompt_eligible'] ?? null) !== $eligible
                || in_array('reply_prompt', array_column($before['stages'], 'stage'), true)
                || $candidateStages !== ($eligible ? ['completed'] : [])) {
                return null;
            }
            if ($eligible) {
                foreach ([$before, $turn] as $reply) {
                    if (! in_array($reply['language'], $languages, true) || ($reply['reply_path'] ?? null) !== 'generated'
                        || ! array_any($reply['stages'], fn (array $stage): bool => $stage['stage'] === 'validation' && $stage['status'] === 'completed')) {
                        return null;
                    }
                }
                $assistedPair = true;
            }
        }

        return $assistedPair;
    }

    /** @return array<mixed> */
    private function readReport(string $path): array
    {
        if (! is_file($path) || filesize($path) > 20_000_000) {
            throw new \RuntimeException;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException;
        }
        $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new \RuntimeException;
        }

        return $data;
    }
}
