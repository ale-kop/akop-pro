{{-- No navbar row: it only repeated "Agenda" above the heading that says it. --}}
<x-layouts.layout title="Agenda" :navbar="false" fluid full-height>
    <div class="flex shrink-0 flex-wrap items-baseline gap-x-3.5 gap-y-1 pt-4">
        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">Agenda</div>
        <div class="text-sm text-muted">Tarefas, eventos e compromissos, dia a dia.</div>
    </div>

    {{-- Everything that moves lives in the component: the label, the arrows and
         the columns are one slot on purpose. Split across the slot boundary,
         the board updated and the navigation around it did not — the label went
         on naming last week, and an arrow went on carrying the week it was
         first rendered with, so a second click re-requested the week already on
         screen and the page appeared to freeze.

         `min-h-0` is what lets the board actually shrink to the space left over
         rather than pushing past the fold: a flex child's default minimum is
         its content, and without this the columns would size to the busiest day
         and take the whole page with them. --}}
    <div class="mt-6 min-h-0 flex-1">
        <x-calendar.board :user="auth()->user()" :week="$week" :scope="$scope" :days="$days" />
    </div>
</x-layouts.layout>
