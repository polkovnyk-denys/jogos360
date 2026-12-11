<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;

trait BotForms
{
    private function formsList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $forms = $this->query(
            'SELECT f.*,
                (SELECT COUNT(*) FROM {{read:form_questions:q}} WHERE q.form_id = f.id) AS questions,
                (SELECT COUNT(*) FROM {{read:form_submissions:s}} WHERE s.form_id = f.id) AS submissions
             FROM {{read:forms:f}} ORDER BY f.id DESC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_form_new'), 'cb_form_new')]];
        foreach (array_slice($forms, 0, BotConfig::PAGE) as $form) {
            $buttons[] = [$this->button($this->adminUi($user, 'form_row', [
                'status' => $form['enabled'] ? '●' : '○',
                'title' => $form['title'],
                'questions' => $form['questions'],
                'submissions' => $form['submissions'],
            ]), "cb_form_info:{$form['id']}")];
        }
        $this->send($user, $this->adminUi($user, 'forms_title'), $this->pages(
            $user, $buttons, 'cb_forms:', $page, count($forms) === $limit, [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')], true,
        ));
    }

    private function beginFormCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'form_create']);
        $this->send($user, $this->adminUi($user, 'form_name_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_forms:0')],
        ]);
    }

    private function saveNewForm(int $user, string $text): void
    {
        if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
            $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

            return;
        }
        $id = $this->transaction(function () use ($text): int {
            $this->query(
                'INSERT INTO bot_forms (store_id, id, title, enabled, created_at) VALUES ({{store}}, {{next:forms}}, ?, 1, ?)',
                [$text, time()],
            );

            return (int) $this->database->lastInsertId();
        });
        $this->saveSession($user, null);
        $this->formInfo($user, $id);
    }

    private function formInfo(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ?', [$id]);
        if (! $form) {
            $this->formsList($user, 0);

            return;
        }
        $questions = $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$id])->fetchAll();
        $submissions = (int) $this->query('SELECT COUNT(*) FROM {{read:form_submissions}} WHERE form_id = ?', [$id])->fetchColumn();
        $link = "form_{$id}";
        $username = $this->botUsername();
        if ($username !== '') {
            $link = "https://t.me/{$username}?start=form_{$id}";
        }
        $status = $this->adminUi($user, $form['enabled'] ? 'form_status_on' : 'form_status_off');
        $text = $this->adminUi($user, 'form_card', [
            'title' => $form['title'],
            'id' => $id,
            'status' => $status,
            'questions' => count($questions),
            'submissions' => $submissions,
            'link' => $link,
        ]);
        if ($questions !== []) {
            $text .= "\n\n".$this->adminUi($user, 'form_questions_hdr');
            foreach ($questions as $index => $question) {
                $kind = $this->adminUi($user, $question['kind'] === 'choice' ? 'form_kind_choice' : 'form_kind_text');
                $text .= "\n".($index + 1).". [{$kind}] ".$question['prompt'];
            }
        }
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_form_q_text'), "cb_form_q_text:{$id}"), $this->button($this->adminUi($user, 'btn_form_q_choice'), "cb_form_q_choice:{$id}")],
            [$this->button($this->adminUi($user, 'btn_form_stats'), "cb_form_stats:{$id}.0")],
            [$this->button($this->adminUi($user, $form['enabled'] ? 'btn_disable' : 'btn_enable'), "cb_form_toggle:{$id}"), $this->button($this->adminUi($user, 'btn_delete'), "cb_form_del:{$id}")],
            [$this->button($this->adminUi($user, 'btn_to_forms'), 'cb_forms:0')],
        ]);
    }

    private function beginFormQuestion(int $user, int $formId, string $kind): void
    {
        if (! $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [$formId])) {
            return;
        }
        $this->saveSession($user, ['type' => 'form_question', 'form_id' => $formId, 'kind' => $kind, 'step' => 'prompt']);
        $this->send($user, $this->adminUi($user, 'form_q_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "cb_form_info:{$formId}")],
        ]);
    }

    private function formQuestionInput(int $user, array $session, string $text): void
    {
        $formId = (int) $session['form_id'];
        if ($session['step'] === 'prompt') {
            if ($text === '' || mb_strlen($text) > 500) {
                $this->send($user, $this->adminUi($user, 'form_q_invalid'));

                return;
            }
            if ($session['kind'] === 'choice') {
                $this->saveSession($user, [...$session, 'step' => 'options', 'prompt' => $text]);
                $this->send($user, $this->adminUi($user, 'form_opts_prompt'), [
                    [$this->button($this->adminUi($user, 'btn_cancel'), "cb_form_info:{$formId}")],
                ]);

                return;
            }
            $this->saveFormQuestion($formId, 'text', $text, null);
            $this->formInfo($user, $formId);

            return;
        }
        if ($session['step'] === 'options') {
            $options = array_values(array_filter(
                array_map('trim', preg_split('/\R/u', $text)),
                static fn (string $option): bool => $option !== '',
            ));
            if (count($options) < 2 || count($options) > 8) {
                $this->send($user, $this->adminUi($user, 'form_opts_invalid'));

                return;
            }
            foreach ($options as $option) {
                if (mb_strlen($option) > 60) {
                    $this->send($user, $this->adminUi($user, 'form_opt_len_invalid'));

                    return;
                }
            }
            $this->saveFormQuestion($formId, 'choice', $session['prompt'], $options);
            $this->formInfo($user, $formId);
        }
    }

    private function saveFormQuestion(int $formId, string $kind, string $prompt, ?array $options): void
    {
        $this->transaction(function () use ($formId, $kind, $prompt, $options): void {
            $position = 1 + (int) $this->query('SELECT COALESCE(MAX(position), 0) FROM {{read:form_questions}} WHERE form_id = ?', [$formId])->fetchColumn();
            $this->query(
                'INSERT INTO bot_form_questions (store_id, id, form_id, position, kind, prompt, options)
                 VALUES ({{store}}, {{next:form_questions}}, ?, ?, ?, ?, ?)',
                [$formId, $position, $kind, $prompt, $options !== null ? json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null],
            );
        });
    }

    private function toggleForm(int $user, int $id): void
    {
        $this->query('UPDATE bot_forms SET enabled = 1 - enabled WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->formInfo($user, $id);
    }

    private function deleteForm(int $user, int $id): void
    {
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_form_submissions WHERE {{store}} = store_id AND form_id = ?', [$id]);
            $this->query('DELETE FROM bot_form_questions WHERE {{store}} = store_id AND form_id = ?', [$id]);
            $this->query('DELETE FROM bot_forms WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->formsList($user, 0);
    }

    private function formStats(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,7})$/D', $argument, $match)) {
            return;
        }
        $formId = (int) $match[1];
        $page = (int) $match[2];
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ?', [$formId]);
        if (! $form) {
            return;
        }
        $questions = $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$formId])->fetchAll();
        $allSubs = $this->query('SELECT * FROM {{read:form_submissions}} WHERE form_id = ? ORDER BY id DESC', [$formId])->fetchAll();
        $total = count($allSubs);

        $choiceTotals = [];
        foreach ($questions as $question) {
            if ($question['kind'] === 'choice') {
                $options = json_decode((string) $question['options'], true) ?: [];
                $choiceTotals[$question['id']] = array_fill_keys($options, 0);
            }
        }
        foreach ($allSubs as $sub) {
            foreach (json_decode($sub['answers'], true) ?: [] as $entry) {
                $qId = $entry['question_id'] ?? null;
                $ans = $entry['answer'] ?? null;
                if ($qId !== null && is_string($ans) && isset($choiceTotals[$qId][$ans])) {
                    $choiceTotals[$qId][$ans]++;
                }
            }
        }

        $text = $this->adminUi($user, 'form_stats_header', ['title' => $form['title'], 'total' => $total]);
        foreach ($questions as $question) {
            if ($question['kind'] === 'choice') {
                $text .= "\n\n{$question['prompt']}";
                foreach ($choiceTotals[$question['id']] as $opt => $count) {
                    $pct = $total > 0 ? (int) round($count * 100 / $total) : 0;
                    $text .= "\n— {$opt}: {$count} ({$pct}%)";
                }
            }
        }

        $limit = BotConfig::PAGE + 1;
        $slice = array_slice($allSubs, $page * BotConfig::PAGE, $limit);
        foreach (array_slice($slice, 0, BotConfig::PAGE) as $sub) {
            $items = [];
            foreach (json_decode($sub['answers'], true) ?: [] as $entry) {
                $items[] = ($entry['prompt'] ?? '').': '.($entry['answer'] ?? '');
            }
            $summary = mb_strimwidth(implode('; ', $items), 0, 160, '…');
            $text .= "\n\n#{$sub['id']} · ID {$sub['user_id']}\n{$summary}";
        }

        $this->send($user, mb_strimwidth($text, 0, 3900, '…'), $this->pages(
            $user, [], "cb_form_stats:{$formId}.", $page, count($slice) === $limit, [$this->button($this->adminUi($user, 'btn_to_form'), "cb_form_info:{$formId}")], true,
        ));
    }

    private function startForm(int $user, int $formId): void
    {
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ? AND enabled = 1', [$formId]);
        $questions = $form ? $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$formId])->fetchAll() : [];
        if (! $form || $questions === []) {
            $this->menu($user);

            return;
        }
        $state = ['type' => 'form', 'form_id' => $formId, 'index' => 0, 'answers' => []];
        $this->saveSubscriberState($user, $state);
        $this->sendFormQuestion($user, $form, $questions[0]);
    }

    private function sendFormQuestion(int $user, array $form, array $question): void
    {
        $buttons = [];
        if ($question['kind'] === 'choice') {
            $options = json_decode((string) $question['options'], true) ?: [];
            foreach ($options as $idx => $label) {
                $buttons[] = [$this->button($label, "form_ans:{$idx}")];
            }
        }
        $buttons[] = [$this->button($this->ui($user, 'cancel'), 'cancel_form')];
        $this->send($user, "{$form['title']}\n\n{$question['prompt']}", $buttons);
    }

    private function submitFormChoice(int $user, string $argument): void
    {
        if (! ctype_digit($argument)) {
            return;
        }
        $state = $this->subscriberState($user);
        if (($state['type'] ?? '') !== 'form') {
            return;
        }
        $formId = (int) $state['form_id'];
        $questions = $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$formId])->fetchAll();
        $question = $questions[$state['index']] ?? null;
        if (! $question || $question['kind'] !== 'choice') {
            return;
        }
        $options = json_decode((string) $question['options'], true) ?: [];
        $idx = (int) $argument;
        if (! isset($options[$idx])) {
            return;
        }
        $this->recordFormAnswer($user, $state, $questions, $question, $options[$idx]);
    }

    private function submitFormText(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $state = $this->subscriberState($user);
        if (($state['type'] ?? '') !== 'form') {
            return false;
        }
        $formId = (int) $state['form_id'];
        $questions = $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$formId])->fetchAll();
        $question = $questions[$state['index']] ?? null;
        if (! $question || $question['kind'] !== 'text') {
            return false;
        }
        $this->recordFormAnswer($user, $state, $questions, $question, mb_substr($text, 0, 1000));

        return true;
    }

    private function recordFormAnswer(int $user, array $state, array $questions, array $question, string $answer): void
    {
        $state['answers'][] = [
            'question_id' => (int) $question['id'],
            'prompt' => $question['prompt'],
            'answer' => $answer,
        ];
        $state['index']++;
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ?', [$state['form_id']]);
        if (isset($questions[$state['index']]) && $form) {
            $this->saveSubscriberState($user, $state);
            $this->sendFormQuestion($user, $form, $questions[$state['index']]);

            return;
        }
        $this->clearSubscriberState($user);
        $this->transaction(function () use ($state, $user): void {
            $this->query(
                'INSERT INTO bot_form_submissions (store_id, id, form_id, user_id, answers, submitted_at)
                 VALUES ({{store}}, {{next:form_submissions}}, ?, ?, ?, ?)',
                [$state['form_id'], $user, json_encode($state['answers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), time()],
            );
        });
        $thanks = ($form['thanks_text'] ?? '') !== '' ? $form['thanks_text'] : $this->ui($user, 'form_thanks');
        $this->send($user, $thanks, $this->allowProjects ? [[$this->button($this->ui($user, 'home'), 'menu')]] : []);
    }
}
