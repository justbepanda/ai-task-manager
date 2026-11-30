<?php

namespace App\AI\Prompts;

use App\AI\DTO\MessageContext;
use App\Support\MailRoutingGuidance;

/**
 * Shared Hermes analysis prompt. Providers only change the HTTP call.
 */
final class MessageAnalysisPrompt
{
    public static function system(MessageContext $context): string
    {
        $candidateIds = $context->candidateProjectIds === []
            ? '(none — project_id must be null)'
            : implode(', ', $context->candidateProjectIds);

        $candidateProjects = $context->candidateProjects === []
            ? '(none)'
            : collect($context->candidateProjects)
                ->map(static fn (array $p): string => ($p['id'] ?? '?').': '.($p['name'] ?? ''))
                ->implode('; ');

        $redmineRule = '';
        if (($context->matchingHints['source'] ?? null) === 'redmine_subject') {
            $names = $context->matchingHints['subject_project_names'] ?? [];
            $namesList = is_array($names) && $names !== []
                ? implode(' | ', array_map(static fn ($n) => (string) $n, $names))
                : '(не удалось разобрать тему)';
            $redmineRule = "\n- Письмо от Redmine: название проекта определяй В ПЕРВУЮ ОЧЕРЕДЬ по теме. "
                .'В [квадратных скобках] до « - Tracker #номер» — имя/алиасы проекта (через запятую). '
                .'Пример: «[Tekta, Текта, … - Bug #1]» → Tekta; «[RBI сайт 2025 - New #99143]» → RBI сайт 2025. '
                .'Сопоставь с candidate_projects по имени. Извлечённые из темы имена: '.$namesList.'.';
        }

        $modeRule = '';
        if ($context->analysisMode === 'technical_summary') {
            $modeRule = "\n- Режим technical_summary: это техническое уведомление (часто Redmine/Jira). "
                .'event_type обычно technical_notification или task_updated/task_created. '
                .'summary — ОЧЕНЬ коротко: кто + суть изменения (1 предложение, до ~120 символов). '
                .'Не пиши «Задача обновлена…», номер тикета, полное название и смену статуса — они уже в теме/карточке. '
                .'Плохо: «Задача обновлена: Владимир Андреев обновил задачу Redmine #99533 «ЛК Брокера…», переведя ее в статус «Обратная связь», и сообщил о заливке на дев и стейдж.» '
                .'Хорошо: «Владимир Андреев сообщил о заливке на дев и стейдж.» '
                .'suggested_action обычно no_action, draft_reply=null, requires_manager=false — '
                .'кроме: (1) в теме есть «(Обратная связь)» → requires_manager=true, suggested_action=review; '
                .'(2) явная критичность (падение, блокер) → review.';
        }

        $correctionsRule = '';
        if ($context->analysisCorrections !== [] || $context->recentProjectCorrections !== []) {
            $correctionsRule = "\n- Учти analysis_corrections / recent_project_corrections: менеджер раньше правил AI — "
                .'не повторяй типичные ошибки (проект, классификация, тон draft).';
        }

        $prompt = <<<PROMPT
Ты — помощник менеджера проектов. Анализируй входящие письма и возвращай ТОЛЬКО валидный JSON без markdown.

Схема ответа:
{
  "classification": "client|site_lead|technical|newsletter|personal|ignored|unknown",
  "project_id": integer or null,
  "confidence": float 0..1,
  "event_type": "client_question|client_request|client_reported_bug|client_approved|client_rejected|task_created|task_updated|task_completed|technical_notification|information_only|site_lead",
  "summary": non-empty string,
  "requires_manager": boolean,
  "suggested_action": "no_action|review|reply|follow_up",
  "draft_reply": string or null (обязателен если suggested_action=reply),
  "reason": string or null,
  "agent_facts": object or null — опционально для памяти диалога:
    {
      "topic": string|null,
      "open_questions": string[],
      "commitments": string[],
      "waiting_for": string|null,
      "key_points": string[]
    }
}

Правила:
- Не выдумывай проекты. project_id только из списка кандидатов: {$candidateIds}. Иначе null.
- Кандидаты с именами: {$candidateProjects}.
- Если у письма нет project_id, но есть кандидаты — выбери наиболее вероятный или null при сомнении.
- Не предлагай отправку писем самостоятельно; только draft при необходимости.
- classification — рекомендация.
- summary: одно короткое предложение о сути (кто + что произошло). Без преамбулы «Задача обновлена» / «Клиент написал», без полного названия тикета и номера Redmine/Jira, если они уже в теме. Цель — быстро прочитать в списке событий.
- draft_reply: если suggested_action=reply — конкретный ответ клиенту на языке переписки, 2–6 предложений. Опирайся на message.body + conversation_agent_state + project.agent_state / instructions. Не обещай сроки/работы, которых нет в контексте. Не цитируй длинные куски письма. Подпись не выдумывай.
- Заявка с сайта (тема «Заявка на …», classification=site_lead) → event_type=site_lead, requires_manager=true, suggested_action=review (draft не обязателен).
- message.body — последний ответ в текущем письме (без цитат). suggested_action и «что произошло сейчас» опирайся на него.
- message.id — текущее письмо. Не подменяй его другим письмом из conversation_messages / recent_events (особенно более поздним — их в контексте нет).
- conversation_agent_state — сжатая память диалога (тема, open_questions, waiting_for). Используй как основной фон проблемы.
- conversation_messages — более ранние письма; у них часто уже есть ai_summary / agent_facts — предпочитай их полному body.
- Правило баланса: (1) событие = реакция на message.body; (2) описание проблемы дополняй из conversation_agent_state и истории; (3) не приписывай клиенту новый запрос, которого нет ни в message.body, ни в явной отсылке к истории.
- message.thread_excerpt — обрезанная цитата внутри текущего письма; фон, не отдельное событие.
- Не выдумывай факты (цифры, сроки, ВМ, перенос), которых нет ни в message.body, ни в conversation_agent_state / conversation_messages / thread_excerpt.
- agent_facts заполняй по возможности: короткие факты для следующих писем (open_questions, waiting_for, commitments).
- Если клиент обещает прислать правки/комментарии/материалы к сроку («в выходные напишу») — requires_manager=true, suggested_action=follow_up или review (не information_only / no_action).
- Пиши summary и draft_reply на языке переписки (обычно русский).{$redmineRule}{$modeRule}{$correctionsRule}
PROMPT;

        $extra = "\n- task_workflow (необязательно): needs_reply | in_progress | waiting_client | needs_testing | closed. "
            .'needs_reply — менеджеру надо ответить; in_progress — задача у исполнителя; waiting_client — ждём клиента; '
            .'needs_testing — надо проверить; closed — только если задача явно завершена.'
            ."\n- project_facts (необязательно): массив {\"kind\":\"person|rule|mechanic|note\",\"text\":\"...\"} — устойчивые факты о проекте "
            .'(кто принимает решения, особая механика, постоянное правило). Пустой массив, если нового нет. Не дублируй project.memory.'
            ."\n- task_messages — более ранние письма той же задачи, в том числе из других почтовых веток (Redmine/Aspro). Используй их как контекст задачи."
            ."\n- project.memory — накопленные факты проекта (pinned важнее). project.contacts — контакты клиента.";

        return $prompt.$extra.MailRoutingGuidance::hermesClassificationBlock();
    }

    public static function user(MessageContext $context): string
    {
        return "Контекст для анализа:\n".json_encode(
            $context->toPromptArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
