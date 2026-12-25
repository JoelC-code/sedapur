@if ($paginator->hasPages())
    <nav class="mt-3 flex items-center justify-between gap-2 text-sm" aria-label="Halaman">
        @if ($paginator->onFirstPage())
            <span class="btn-soft pointer-events-none opacity-40"><x-icon name="chevron-left" class="size-4" /> <span class="sr-only sm:not-sr-only">Sebelumnya</span></span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" class="btn-soft" rel="prev"><x-icon name="chevron-left" class="size-4" /> <span class="sr-only sm:not-sr-only">Sebelumnya</span></a>
        @endif
        <span class="text-xs whitespace-nowrap text-muted">Hal {{ $paginator->currentPage() }} dari {{ $paginator->lastPage() }}</span>
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" class="btn-soft" rel="next"><span class="sr-only sm:not-sr-only">Berikutnya</span> <x-icon name="chevron-right" class="size-4" /></a>
        @else
            <span class="btn-soft pointer-events-none opacity-40"><span class="sr-only sm:not-sr-only">Berikutnya</span> <x-icon name="chevron-right" class="size-4" /></span>
        @endif
    </nav>
@endif
