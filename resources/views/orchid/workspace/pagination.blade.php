@if($paginator->hasPages())
<nav aria-label="Страницы раздела" class="mw-pagination">
    <span class="mw-muted">Страница {{ $paginator->currentPage() }} из {{ $paginator->lastPage() }} · Показано {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} из {{ $paginator->total() }}</span>
    <div class="mw-workflow-buttons">
        @if(!$paginator->onFirstPage())<a class="btn btn-sm btn-outline-secondary" rel="prev" href="{{ $paginator->previousPageUrl() }}#{{ $section }}">← Назад</a>@endif
        @if($paginator->hasMorePages())<a class="btn btn-sm btn-outline-secondary" rel="next" href="{{ $paginator->nextPageUrl() }}#{{ $section }}">Далее →</a>@endif
    </div>
</nav>
@endif
