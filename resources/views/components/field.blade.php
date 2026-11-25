@props(['name', 'label', 'type' => 'text', 'value' => null, 'help' => null, 'id' => null])
@php $id = $id ?? 'f_'.str_replace(['.', '[', ']'], '_', $name); $errorKey = str_replace(['[', ']'], ['.', ''], $name); @endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="label">{{ $label }}</label>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" value="{{ old($errorKey, $value) }}"
           {{ $attributes->except('class')->merge(['class' => 'input'.($errors->has($errorKey) ? ' border-brand-crimson' : '')]) }}
           @error($errorKey) aria-invalid="true" aria-describedby="{{ $id }}_error" @enderror>
    @if ($help && ! $errors->has($errorKey))
        <p class="caption-5 mt-1 text-slate-500">{{ $help }}</p>
    @endif
    @error($errorKey)
        <p id="{{ $id }}_error" class="field-error">{{ $message }}</p>
    @enderror
</div>
