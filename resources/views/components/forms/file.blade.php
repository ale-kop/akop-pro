@props([
    'name' => 'file',
    'accept' => null,
    'text' => 'Arraste um arquivo ou',
    'action' => 'procure',
    'hint' => 'PDF, DOCX ou XLSX até 10 MB',
])

<label {{ $attributes->class('block cursor-pointer rounded-xl border-[1.5px] border-dashed border-line-2 p-card text-center transition-colors duration-150 ease-[cubic-bezier(.32,.72,0,1)] hover:border-accent-line hover:bg-accent-soft data-[dragover=true]:border-accent data-[dragover=true]:bg-accent-soft') }} data-ak-dropzone>
    <input type="file" name="{{ $name }}" @if ($accept) accept="{{ $accept }}" @endif hidden data-dz-input>
    <span class="mx-auto mb-2.5 flex h-10 w-10 items-center justify-center rounded-[11px] bg-raised text-muted [&_svg]:size-icon-lg">
        <x-heroicon-o-cloud-arrow-up />
    </span>
    <span class="text-sm font-medium text-ink [&_b]:font-medium [&_b]:text-accent" data-dz-text data-default="{{ $text }}">{{ $text }} <b>{{ $action }}</b></span>
    <span class="mt-[3px] block text-xs text-muted">{{ $hint }}</span>
</label>
