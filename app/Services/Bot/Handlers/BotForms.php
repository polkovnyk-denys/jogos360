<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Telegram\TelegramApi;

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
            $link = $this->telegramStartLink($username, "form_{$id}");
        }
        $status = $this->adminUi($user, $form['enabled'] ? 'form_status_on' : 'form_status_off');
        $text = $this->adminUi($user, 'form_card', [
            'title' => $form['title'],
            'id' => $id,
            'status' => $status,
            'questions' => count($questions),
            'submissions' => $submissions,
            'link' => $link,
        ])."\n".$this->adminUi($user, 'form_media_line', [
            'media' => $this->productMediaLabel($user, $form['media_kind'] ?? null),
        ])."\n\n".$this->adminUi($user, 'form_card_help');
        if ($questions !== []) {
            $text .= "\n\n".$this->adminUi($user, 'form_questions_hdr');
            foreach ($questions as $index => $question) {
                $kind = $this->adminUi($user, $question['kind'] === 'choice' ? 'form_kind_choice' : 'form_kind_text');
                $text .= "\n".($index + 1).". [{$kind}] ".$question['prompt'];
            }
        }
        $hasMedia = ($form['media_kind'] ?? '') !== '' && ($form['file_id'] ?? '') !== '';
        $mediaBtn = $hasMedia
            ? $this->button($this->adminUi($user, 'btn_prod_media_del'), "cb_form_del_media:{$id}")
            : $this->button($this->adminUi($user, 'btn_prod_media_add'), "cb_form_media:{$id}");
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_form_q_text'), "cb_form_q_text:{$id}")],
            [$this->button($this->adminUi($user, 'btn_form_q_choice'), "cb_form_q_choice:{$id}")],
            [$mediaBtn, $this->button($this->adminUi($user, 'btn_prod_preview'), "cb_form_preview:{$id}")],
            [$this->button($this->adminUi($user, 'btn_form_stats'), "cb_form_stats:{$id}.0")],
            [$this->button($this->adminUi($user, $form['enabled'] ? 'btn_disable' : 'btn_enable'), "cb_form_toggle:{$id}"), $this->button($this->adminUi($user, 'btn_delete'), "cb_form_del:{$id}")],
            [$this->button($this->adminUi($user, 'btn_to_forms'), 'cb_forms:0')],
        ]);
    }

    private function beginFormMedia(int $user, int $id): void
    {
        if (! $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [$id])) {
            return;
        }
        if (! $this->hasBot()) {
            $this->send($user, $this->adminUi($user, 'bot_required_for_media'));

            return;
        }
        $this->saveSession($user, ['type' => 'form_media', 'form_id' => $id]);
        $this->send($user, $this->adminUi($user, 'form_media_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "cb_form_info:{$id}")],
        ]);
    }

    private function saveFormMedia(int $user, array $session, array $message, ?array $content = null): void
    {
        $id = (int) ($session['form_id'] ?? 0);
        if (! $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [$id])) {
            $this->saveSession($user, null);

            return;
        }
        $content ??= $this->lessonContent($message);
        if ($content === null || $content[0] === 'text' || ! is_string($content[1]) || $content[1] === '') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), "cb_form_info:{$id}")],
            ]);

            return;
        }
        [$kind, $fileId] = $content;
        $this->query('UPDATE bot_forms SET media_kind = ?, file_id = ? WHERE {{store}} = store_id AND id = ?', [$kind, $fileId, $id]);
        $this->saveSession($user, null);
        $this->formInfo($user, $id);
    }

    private function deleteFormMedia(int $user, int $id): void
    {
        $this->query('UPDATE bot_forms SET media_kind = NULL, file_id = NULL WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->formInfo($user, $id);
    }

    private function previewForm(int $user, int $id): void
    {
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ?', [$id]);
        if (! $form) {
            return;
        }
        $questions = $this->query('SELECT * FROM {{read:form_questions}} WHERE form_id = ? ORDER BY position, id', [$id])->fetchAll();
        $backAction = "cb_form_info:{$id}";
        if ($questions !== []) {
            $question = $questions[0];
            $body = "{$form['title']}\n\n{$question['prompt']}";
            $buttons = $this->buildFormQuestionButtons($user, $question, $backAction);
        } else {
            $body = "{$form['title']}\n\n".$this->adminUi($user, 'form_preview_empty');
            $buttons = [[$this->button($this->adminUi($user, 'btn_back'), $backAction)]];
        }
        $this->deliverFormScreen($user, $form, $body, $buttons, preview: true);
    }

    private function beginFormQuestion(int $user, int $formId, string $kind): void
    {
        if (! $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [$formId])) {
            return;
        }
        $this->saveSession($user, ['type' => 'form_question', 'form_id' => $formId, 'kind' => $kind, 'step' => 'prompt']);
        $promptKey = $kind === 'choice' ? 'form_q_choice_prompt' : 'form_q_text_prompt';
        $this->send($user, $this->adminUi($user, $promptKey), [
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
        $report = $this->buildFormStatsReport($user, $formId);
        if ($report === null) {
            return;
        }
        if ($report['total'] === 0) {
            $emptyText = $report['header']."\n\n".$this->adminUi($user, 'form_stats_empty');
            $this->send(
                $user,
                $emptyText,
                [[$this->button($this->adminUi($user, 'btn_to_form'), "cb_form_info:{$formId}")]],
                entities: TelegramApi::boldHeadingEntities($emptyText),
            );

            return;
        }

        $maxMessageUtf16 = 3800;
        $headerUtf16 = TelegramApi::utf16Length($report['header']);
        $totalWithCardsUtf16 = $headerUtf16 + array_sum(array_column($report['cards'], 'utf16'));
        $fitsSingle = $totalWithCardsUtf16 <= $maxMessageUtf16;

        if ($fitsSingle) {
            $head = $report['header'];
            $pages = [$report['cards']];
        } else {
            $notice = "\n\n".$this->adminUi($user, 'form_stats_txt_notice', ['total' => $report['total']]);
            $headBudget = max(200, 1800 - TelegramApi::utf16Length($notice));
            $head = $this->trimToUtf16($report['header'], $headBudget).$notice;
            $pages = $this->paginateFormCards($report['cards'], max(400, $maxMessageUtf16 - TelegramApi::utf16Length($head)), 10);
        }

        $pageCount = count($pages);
        $page = min($page, max(0, $pageCount - 1));
        $pageCards = $pages[$page] ?? [];
        [$text, $entities] = $this->renderFormStatsPage($head, $pageCards, $maxMessageUtf16);

        $keyboard = [];
        if ($page > 0 || $page + 1 < $pageCount) {
            $nav = [];
            if ($page > 0) {
                $nav[] = $this->button($this->adminUi($user, 'btn_back'), "cb_form_stats:{$formId}.".($page - 1));
            }
            if ($page + 1 < $pageCount) {
                $nav[] = $this->button($this->adminUi($user, 'btn_next'), "cb_form_stats:{$formId}.".($page + 1));
            }
            $keyboard[] = $nav;
        }
        $keyboard[] = [$this->button($this->adminUi($user, 'btn_form_export_txt'), "cb_form_export:{$formId}")];
        $keyboard[] = [$this->button($this->adminUi($user, 'btn_to_form'), "cb_form_info:{$formId}")];

        $this->send($user, $text, $keyboard, entities: $entities);

        if (! $fitsSingle && $page === 0) {
            $this->sendFormStatsDocument($user, $report);
        }
    }

    private function exportFormStatsTxt(int $user, int $formId): void
    {
        $report = $this->buildFormStatsReport($user, $formId);
        if ($report === null) {
            return;
        }
        if ($report['total'] === 0) {
            $this->answerCallbackAlert($this->adminUi($user, 'form_stats_empty'));

            return;
        }
        $this->sendFormStatsDocument($user, $report);
    }

    /** Load form analytics, poll counts, subscriber profiles, and formatted submission cards. */
    private function buildFormStatsReport(int $user, int $formId): ?array
    {
        $form = $this->row('SELECT * FROM {{read:forms}} WHERE id = ?', [$formId]);
        if (! $form) {
            return null;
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
            foreach (json_decode((string) $sub['answers'], true) ?: [] as $entry) {
                $qId = $entry['question_id'] ?? null;
                $ans = $entry['answer'] ?? null;
                if ($qId !== null && is_string($ans) && isset($choiceTotals[$qId][$ans])) {
                    $choiceTotals[$qId][$ans]++;
                }
            }
        }

        $header = $this->adminUi($user, 'form_stats_header', ['title' => $form['title'], 'total' => $total]);
        foreach ($questions as $question) {
            if ($question['kind'] === 'choice') {
                $header .= "\n\n{$question['prompt']}";
                foreach ($choiceTotals[$question['id']] as $opt => $count) {
                    $pct = $total > 0 ? (int) round($count * 100 / $total) : 0;
                    $header .= "\n— {$opt}: {$count} ({$pct}%)";
                }
            }
        }

        $subscribers = $this->loadSubscriberProfiles(array_column($allSubs, 'user_id'));
        $cards = array_map(fn (array $sub): array => $this->formatFormSubmissionCard($user, $sub, $subscribers), $allSubs);

        return [
            'form' => $form,
            'total' => $total,
            'header' => $header,
            'cards' => $cards,
        ];
    }

    /** Batch-load subscriber usernames and first names for respondent attribution. */
    private function loadSubscriberProfiles(array $userIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        $profiles = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $this->query(
                "SELECT user_id, username, first_name FROM {{read:subscribers}} WHERE user_id IN ({$placeholders})",
                $chunk,
            )->fetchAll();
            foreach ($rows as $row) {
                $profiles[(int) $row['user_id']] = $row;
            }
        }

        return $profiles;
    }

    /** Format a single submission into a metadata header and structured Q&A block for Quotes and .txt export. */
    private function formatFormSubmissionCard(int $user, array $sub, array $subscribers): array
    {
        $uid = (int) $sub['user_id'];
        $profile = $subscribers[$uid] ?? [];
        $name = trim((string) ($profile['first_name'] ?? ''));
        $username = ltrim(trim((string) ($profile['username'] ?? '')), '@');
        $identity = match (true) {
            $name !== '' && $username !== '' => "{$name} (@{$username})",
            $username !== '' => "@{$username}",
            $name !== '' => $name,
            default => '',
        };
        $headerParts = ["#{$sub['id']}", "ID {$uid}"];
        if ($identity !== '') {
            $headerParts[] = $identity;
        }
        $submittedAt = (int) ($sub['submitted_at'] ?? 0);
        if ($submittedAt > 0) {
            $headerParts[] = $this->date($submittedAt, $user);
        }
        $header = implode(' · ', $headerParts);

        $qaLines = [];
        foreach (json_decode((string) $sub['answers'], true) ?: [] as $idx => $entry) {
            $num = $idx + 1;
            $prompt = trim((string) ($entry['prompt'] ?? ''));
            $ans = trim((string) ($entry['answer'] ?? ''));
            $ansText = $ans !== '' ? $ans : '—';
            $qaLines[] = $prompt !== '' ? "{$num}. {$prompt}\n— {$ansText}" : "{$num}. {$ansText}";
        }
        $quote = $qaLines !== [] ? implode("\n", $qaLines) : '—';
        $utf16 = 3 + TelegramApi::utf16Length($header) + TelegramApi::utf16Length($quote);

        return ['header' => $header, 'quote' => $quote, 'utf16' => $utf16];
    }

    /** Group formatted submission cards into Telegram pages without exceeding the message UTF-16 budget. */
    private function paginateFormCards(array $cards, int $pageBudget, int $maxPerPage): array
    {
        $pages = [];
        $current = [];
        $used = 0;
        foreach ($cards as $card) {
            if ($current !== [] && (count($current) >= $maxPerPage || $used + $card['utf16'] > $pageBudget)) {
                $pages[] = $current;
                $current = [];
                $used = 0;
            }
            $current[] = $card;
            $used += min($card['utf16'], $pageBudget);
        }
        if ($current !== []) {
            $pages[] = $current;
        }

        return $pages;
    }

    /** Assemble one Telegram analytics message with heading bolding and per-submission blockquote entities. */
    private function renderFormStatsPage(string $head, array $cards, int $maxMessageUtf16): array
    {
        $text = $head;
        $entities = TelegramApi::boldHeadingEntities($head);
        $offset = TelegramApi::utf16Length($head);

        foreach ($cards as $card) {
            $remaining = $maxMessageUtf16 - $offset - 3 - TelegramApi::utf16Length($card['header']);
            $quote = $this->trimToUtf16($card['quote'], max(120, $remaining));
            $headerLen = TelegramApi::utf16Length($card['header']);
            $quoteLen = TelegramApi::utf16Length($quote);

            $text .= "\n\n{$card['header']}\n{$quote}";
            $offset += 2;
            if ($headerLen > 0) {
                $entities[] = ['type' => 'bold', 'offset' => $offset, 'length' => $headerLen];
            }
            $offset += $headerLen + 1;
            if ($quoteLen > 0) {
                $entities[] = ['type' => 'blockquote', 'offset' => $offset, 'length' => $quoteLen];
            }
            $offset += $quoteLen;
        }

        return [$text, $entities];
    }

    private function sendFormStatsDocument(int $user, array $report): void
    {
        $formId = (int) $report['form']['id'];
        $caption = $this->adminUi($user, 'form_stats_txt_caption', [
            'title' => mb_strimwidth((string) $report['form']['title'], 0, 80, '…', 'UTF-8'),
            'total' => $report['total'],
        ]);
        $this->sendDocumentBytes($user, "form_{$formId}_responses.txt", $this->buildFormStatsTxt($user, $report), $caption);
    }

    /** Build a complete plain-text report containing choice totals and all untruncated form submissions. */
    private function buildFormStatsTxt(int $user, array $report): string
    {
        $lines = [
            $report['header'],
            '',
            str_repeat('=', 40),
            $this->adminUi($user, 'form_stats_txt_section', ['total' => $report['total']]),
            str_repeat('=', 40),
        ];
        foreach ($report['cards'] as $card) {
            $lines[] = '';
            $lines[] = $card['header'];
            $lines[] = $card['quote'];
            $lines[] = str_repeat('-', 40);
        }

        return implode("\n", $lines)."\n";
    }

    private function trimToUtf16(string $text, int $maxUtf16): string
    {
        if ($maxUtf16 <= 1 || TelegramApi::utf16Length($text) <= $maxUtf16) {
            return $text;
        }
        $slice = mb_substr($text, 0, max(1, $maxUtf16 - 1), 'UTF-8');
        while ($slice !== '' && TelegramApi::utf16Length($slice.'…') > $maxUtf16) {
            $excess = TelegramApi::utf16Length($slice) - $maxUtf16 + 2;
            $drop = max(1, intdiv($excess, 2));
            $slice = mb_substr($slice, 0, max(0, mb_strlen($slice, 'UTF-8') - $drop), 'UTF-8');
        }

        return $slice.'…';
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
        $this->sendFormQuestion($user, $form, $questions[0], showMedia: true);
    }

    private function buildFormQuestionButtons(int $user, array $question, ?string $previewBackAction = null): array
    {
        $buttons = [];
        if ($question['kind'] === 'choice') {
            $options = json_decode((string) $question['options'], true) ?: [];
            foreach ($options as $idx => $label) {
                $buttons[] = [$this->button($label, $previewBackAction ?? "form_ans:{$idx}")];
            }
        }
        $buttons[] = $previewBackAction !== null
            ? [$this->button($this->adminUi($user, 'btn_back'), $previewBackAction)]
            : [$this->button($this->ui($user, 'cancel'), 'cancel_form')];

        return $buttons;
    }

    private function deliverFormScreen(int $user, array $form, string $body, array $buttons, bool $preview = false): void
    {
        if (($form['media_kind'] ?? '') !== '' && ($form['file_id'] ?? '') !== '' && $this->hasBot()) {
            if ($preview) {
                $this->sendPreviewMaterial($user, $form['media_kind'], $form['file_id'], $body, $buttons);

                return;
            }
            $this->sendMaterial($user, $form['media_kind'], $form['file_id'], $body, $buttons, protected: $this->protectContentEnabled());

            return;
        }
        $this->send($user, $body, $buttons);
    }

    private function sendFormQuestion(int $user, array $form, array $question, bool $showMedia = false): void
    {
        $buttons = $this->buildFormQuestionButtons($user, $question);
        $body = "{$form['title']}\n\n{$question['prompt']}";
        if ($showMedia) {
            $this->deliverFormScreen($user, $form, $body, $buttons);

            return;
        }
        $this->send($user, $body, $buttons);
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
