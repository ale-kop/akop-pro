{{-- The three bouncing dots #main-modal and #side-panel show while their
     content loads. --}}
<div {{ $attributes->class('flex gap-1.5') }}>
    <span class="h-2 w-2 animate-bounce rounded-full bg-line-2" style="animation-delay:0s"></span>
    <span class="h-2 w-2 animate-bounce rounded-full bg-line-2" style="animation-delay:.15s"></span>
    <span class="h-2 w-2 animate-bounce rounded-full bg-line-2" style="animation-delay:.3s"></span>
</div>
