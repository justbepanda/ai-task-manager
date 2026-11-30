<?php

declare(strict_types=1);

namespace App\Orchid\Screens;

use App\Orchid\Screens\Task\ProjectTaskListScreen;
use Illuminate\Http\Request;
use Orchid\Support\Facades\Layout;

class DashboardScreen extends ProjectTaskListScreen
{
    public function query(Request $request): iterable
    {
        $filter = $request->input('filter', []);
        $filter = is_array($filter) ? $filter : [];
        if (empty($filter['focus'])) {
            $filter['focus'] = empty($filter['workflow_status']) ? 'attention' : 'all';
        }
        $request->merge(['filter' => $filter]);

        return parent::query($request);
    }

    public function description(): ?string
    {
        return 'Ваш рабочий обзор: решения, ответы клиентам и проверка результатов.';
    }

    protected function listRoute(): string
    {
        return 'platform.main';
    }

    public function layout(): iterable
    {
        return [Layout::view('orchid.workspace.dashboard-focus'), ...parent::layout()];
    }
}
