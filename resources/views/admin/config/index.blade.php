@extends('layouts.portal')

@section('title', 'Configuration')
@section('heading', 'System configuration')
@section('breadcrumb', 'System')

@section('content')
<form method="POST" action="{{ route('admin.config.update') }}" class="card max-w-3xl overflow-hidden">
    @csrf @method('PUT')
    @if ($configs->isEmpty())
        <x-empty-state icon="ph-sliders-horizontal" title="No settings seeded" body="Run php artisan db:seed --class=SystemConfigurationSeeder to load the defaults." />
    @else
        <ul class="divide-y divide-slate-100">
            @foreach ($configs as $c)
                <li class="grid gap-3 p-6 sm:grid-cols-[minmax(0,1fr)_200px] sm:items-center">
                    <div>
                        <label for="cfg_{{ $c->key }}" class="title-4 font-mono text-brand-navy">{{ $c->key }}</label>
                        <p class="caption-5 mt-1 text-slate-500">{{ $c->description }}</p>
                    </div>
                    <div>
                        <input id="cfg_{{ $c->key }}" name="values[{{ $c->key }}]" value="{{ old('values.'.$c->key, $c->value) }}" class="input font-mono" required>
                        @error('values.'.$c->key)<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="flex items-center gap-3 bg-slate-50 p-6">
            <button class="btn-primary">Save settings</button>
            <p class="caption-5 text-slate-500">Every change is written to the audit trail.</p>
        </div>
    @endif
</form>
@endsection
