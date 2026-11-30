<?php

declare(strict_types=1);

namespace App\Orchid\Screens\ManagerAction;

use App\Domain\ManagerActions\ManagerActionService;
use App\Enums\ManagerActionStatus;
use App\Enums\ManagerActionType;
use App\Models\ManagerAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Fields\Group;
use Orchid\Screen\Fields\TextArea;
use Orchid\Screen\Screen;
use Orchid\Screen\Sight;
use Orchid\Support\Color;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class ManagerActionViewScreen extends Screen
{
    public ?ManagerAction $action = null;

    public function query(ManagerAction $manager_action): iterable
    {
        $manager_action->load(['project', 'event', 'message.projectTask.managerExecutor', 'message.projectTask.executors', 'event.message.projectTask.managerExecutor', 'event.message.projectTask.executors']);
        $this->action = $manager_action;

        return [
            'action' => $manager_action,
            'sourceMessage' => $manager_action->message ?? $manager_action->event?->message,
            'nextAction' => ManagerAction::where('status', ManagerActionStatus::Pending)->whereKeyNot($manager_action->id)->latest()->first(),
            'form' => [
                'draft_reply' => $manager_action->draft_reply,
                'manager_notes' => $manager_action->manager_notes,
            ],
        ];
    }

    public function name(): ?string
    {
        return ($this->action?->action_type?->label() ?? 'Действие').' · №'.($this->action?->id ?? '');
    }

    public function description(): ?string
    {
        return 'Решение менеджера, ответ и контекст задачи.';
    }

    public function commandBar(): iterable
    {
        return [
            Link::make('К задаче')->icon('bs.arrow-left')->route('platform.tasks.view', $this->action?->message?->projectTask?->id ?? 0)
                ->canSee($this->action?->message?->projectTask !== null),
            Link::make('Все действия')->icon('bs.list-check')->route('platform.manager-actions'),
        ];
    }

    public function layout(): iterable
    {
        $editable = in_array($this->action?->status, [ManagerActionStatus::Pending, ManagerActionStatus::Edited], true);
        $hasDraft = filled($this->action?->draft_reply);
        $showEditor = $hasDraft || $this->action?->action_type === ManagerActionType::Reply;
        $editor = Layout::rows([
            TextArea::make('form.draft_reply')->title('Ответ')->rows(7)
                ->help('Можно поправить текст перед подтверждением. Ответ не отправляется автоматически.'),
            Button::make('Сохранить черновик')->icon('bs.pencil')->method('editDraft'),
        ])->title($hasDraft ? 'Предложенный ответ' : 'Ответ клиенту');

        $layouts = [Layout::view('orchid.workspace.action-overview')];
        if ($editable) {
            $layouts[] = $showEditor ? $editor : Layout::accordion(['Подготовить ответ, если нужен' => [$editor]])->open([]);
            $layouts[] = Layout::rows([
                TextArea::make('form.manager_notes')->title('Ваша заметка')->placeholder('Результат проверки, договорённость или причина отказа')->rows(2),
                Group::make([
                    Button::make($showEditor ? 'Подтвердить ответ' : 'Принять в работу')->icon('bs.check-circle')->method('approve')->type(Color::SUCCESS),
                    Button::make('Отклонить предложение')->icon('bs.x-circle')->method('reject')->type(Color::LIGHT)->confirm('Отклонить предложение помощника?'),
                ]),
            ])->title('Ваше решение');
        } else {
            $layouts[] = Layout::view('orchid.workspace.action-result');
        }
        if (in_array($this->action?->status, [ManagerActionStatus::Approved, ManagerActionStatus::Edited], true)) {
            $completionFields = [];
            if ($this->action?->status === ManagerActionStatus::Approved) {
                $completionFields[] = TextArea::make('form.manager_notes')->title('Результат обработки')->rows(2)
                    ->placeholder('Что сделано и о чём договорились');
            }
            $completionFields[] = Button::make('Отметить выполненным')->icon('bs.check2-all')->method('complete')->type(Color::SUCCESS);
            $layouts[] = Layout::rows($completionFields)->title('После обработки задачи');
        }
        $layouts[] = Layout::view('orchid.workspace.action-source');
        $layouts[] = Layout::accordion([
            'Служебные сведения' => [
                Layout::legend('action', [
                    Sight::make('id', 'Номер действия'),
                    Sight::make('created_at', 'Создано')->render(fn (ManagerAction $a) => e($a->created_at?->format('d.m.Y H:i') ?? '—')),
                    Sight::make('decided_at', 'Решение принято')->render(fn (ManagerAction $a) => e($a->decided_at?->format('d.m.Y H:i') ?? '—')),
                    Sight::make('confidence', 'Уверенность анализа')->render(fn (ManagerAction $a) => e((string) ($a->event?->confidence ?? '—'))),
                ]),
            ],
        ])->open([]);

        return $layouts;
    }

    public function approve(Request $request, ManagerAction $manager_action, ManagerActionService $service)
    {
        $validated = $request->validate([
            'form.draft_reply' => [$request->has('form.draft_reply') && (filled($manager_action->draft_reply) || $manager_action->action_type === ManagerActionType::Reply) ? 'required' : 'nullable', 'string', 'max:30000'],
            'form.final_reply' => ['nullable', 'string', 'max:30000'],
            'form.manager_notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $form = $validated['form'] ?? [];
        $reply = $form['final_reply'] ?? $form['draft_reply'] ?? null;
        try {
            DB::transaction(function () use ($service, $manager_action, $reply, $form): void {
                if (filled($reply) && $reply !== $manager_action->draft_reply) {
                    $service->edit($manager_action, $reply, $form['manager_notes'] ?? null);
                }
                $service->approve($manager_action, $reply);
                if (array_key_exists('manager_notes', $form)) {
                    $manager_action->update(['manager_notes' => $form['manager_notes']]);
                }
            });
            Toast::info('Решение подтверждено. Ответ не отправлен.');
        } catch (ValidationException $e) {
            Toast::error($e->getMessage());
        }

        return redirect()->route('platform.manager-actions.view', $manager_action);
    }

    public function editDraft(Request $request, ManagerAction $manager_action, ManagerActionService $service)
    {
        $validated = $request->validate([
            'form.draft_reply' => ['required', 'string', 'max:30000'],
            'form.manager_notes' => ['nullable', 'string', 'max:5000'],
        ], ['form.draft_reply.required' => 'Введите текст ответа для сохранения черновика.']);
        try {
            DB::transaction(function () use ($service, $manager_action, $validated): void {
                $service->edit($manager_action, $validated['form']['draft_reply'], $validated['form']['manager_notes'] ?? null);
                if (array_key_exists('manager_notes', $validated['form'])) {
                    $manager_action->update(['manager_notes' => $validated['form']['manager_notes']]);
                }
            });
            Toast::info('Черновик сохранён.');
        } catch (ValidationException $e) {
            Toast::error($e->getMessage());
        }

        return redirect()->route('platform.manager-actions.view', $manager_action);
    }

    public function reject(Request $request, ManagerAction $manager_action, ManagerActionService $service)
    {
        $validated = $request->validate(['form.manager_notes' => ['nullable', 'string', 'max:5000']]);
        try {
            $service->reject($manager_action, $validated['form']['manager_notes'] ?? null);
            Toast::info('Предложение отклонено.');
        } catch (ValidationException $e) {
            Toast::error($e->getMessage());
        }

        return redirect()->route('platform.manager-actions.view', $manager_action);
    }

    public function complete(Request $request, ManagerAction $manager_action, ManagerActionService $service)
    {
        $validated = $request->validate([
            'form.draft_reply' => [$request->has('form.draft_reply') && (filled($manager_action->draft_reply) || $manager_action->action_type === ManagerActionType::Reply) ? 'required' : 'nullable', 'string', 'max:30000'],
            'form.manager_notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $form = $validated['form'] ?? [];
        try {
            DB::transaction(function () use ($service, $manager_action, $form): void {
                if (isset($form['draft_reply']) && $form['draft_reply'] !== $manager_action->draft_reply) {
                    $service->edit($manager_action, $form['draft_reply'], $form['manager_notes'] ?? null);
                }
                $service->complete($manager_action);
                if (array_key_exists('manager_notes', $form)) {
                    $manager_action->update(['manager_notes' => $form['manager_notes']]);
                }
            });
            Toast::info('Действие отмечено как выполненное.');
        } catch (ValidationException $e) {
            Toast::error($e->getMessage());
        }

        return redirect()->route('platform.manager-actions.view', $manager_action);
    }
}
