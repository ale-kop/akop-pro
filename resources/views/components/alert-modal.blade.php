{{--
    `#alert-modal`, which `Modal.loadAlert()` fills — the "Atenção" box an
    AJAX error opens, and the confirmation a `reload` response shows.

    One copy for every layout. It used to be written out in the app layout and
    again, in an older grey palette, in the auth layout — and not at all in the
    marketing one, where `loadAlert()` finds no element and returns without a
    word: a waitlist sign-up the server refused showed nothing. Every layout
    that can send a `data-ak-ajax` request renders this.
--}}
<dialog id="alert-modal" class="fixed inset-0 m-auto w-full max-w-sm rounded-card border border-line-2 p-0 shadow-2xl backdrop:bg-[rgba(26,26,46,.45)] animate-modal-in data-[state=closing]:animate-modal-out">
    <div class="p-6">
        <div class="flex items-start gap-3">
            <div class="mt-0.5 shrink-0">
                <span data-icon-success class="hidden text-lg text-good">✓</span>
                <span data-icon-warning class="hidden text-lg text-hot">⚠</span>
                <span data-icon-error class="hidden text-lg text-bad">✕</span>
                <span data-icon-info class="hidden text-lg text-accent">ℹ</span>
            </div>
            <div class="min-w-0 flex-1">
                <p data-title class="mb-1 text-sm font-semibold text-ink"></p>
                <p data-content class="text-sm text-muted"></p>
            </div>
        </div>
        <div class="mt-5 flex justify-end">
            <x-forms.button type="button" data-close class="bg-ink! hover:bg-ink/90! hover:shadow-none!">OK</x-forms.button>
        </div>
    </div>
</dialog>
