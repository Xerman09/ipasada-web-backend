@extends('layouts.portal')

@php $apps = \App\Models\HelpArticle::APPS; @endphp
@section('title', 'Help center')
@section('heading', 'Help center questions')
@section('breadcrumb', 'System')

@section('content')
    <nav class="mb-4 flex gap-2" aria-label="App">
        @foreach (['PASSENGER' => 'Passenger app', 'DRIVER' => 'Rider app'] as $key => $label)
            <a href="{{ route('admin.content.faqs', ['app' => $key]) }}" @if ($app === $key) aria-current="page" @endif
               class="button-sm rounded-lg px-3 py-2 {{ $app === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">{{ $label }}</a>
        @endforeach
    </nav>
    <p class="caption-5 mb-4 text-slate-500">These are the questions under Account → Help center. Lower numbers show first. Questions for “Both apps” appear in each list. If the app cannot reach the server it shows the questions it shipped with.</p>

    <div class="grid gap-6 xl:grid-cols-[1fr_380px]">
        <div class="space-y-4">
            @forelse ($articles as $a)
                <form method="POST" action="{{ route('admin.content.faqs.update', $a) }}" class="card space-y-3 p-6" x-data="{ open: false }">
                    @csrf @method('PUT')
                    <div class="flex flex-wrap items-start gap-3">
                        <button type="button" @click="open = !open" class="min-w-0 flex-1 text-left">
                            <p class="body-4 text-brand-navy">{{ $a->question }}</p>
                            <p class="caption-5 text-slate-500">#{{ $a->sort_order }} · {{ $apps[$a->app] }} · {{ $a->is_published ? 'Shown' : 'Hidden' }}</p>
                        </button>
                        <button type="button" @click="open = !open" class="btn-ghost" x-text="open ? 'Close' : 'Edit'">Edit</button>
                    </div>
                    <div x-show="open" x-cloak class="space-y-3">
                        <x-field :name="'question'" label="Question" :value="$a->question" required maxlength="200" :id="'q_'.$a->id" />
                        <div><label class="label" for="a_{{ $a->id }}">Answer</label><textarea id="a_{{ $a->id }}" name="answer" rows="4" required maxlength="2000" class="input">{{ $a->answer }}</textarea></div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div><label class="label" for="app_{{ $a->id }}">App</label><select id="app_{{ $a->id }}" name="app" class="input">@foreach ($apps as $k => $l)<option value="{{ $k }}" @selected($a->app === $k)>{{ $l }}</option>@endforeach</select></div>
                            <div><label class="label" for="o_{{ $a->id }}">Order</label><input id="o_{{ $a->id }}" name="sort_order" type="number" min="0" max="9999" value="{{ $a->sort_order }}" class="input"></div>
                            <label class="body-6 flex items-center gap-2 self-end pb-2"><input type="checkbox" name="is_published" value="1" class="size-4 accent-brand-amber" @checked($a->is_published)> Show in the app</label>
                        </div>
                        <div class="flex gap-2">
                            <button class="btn-primary">Save</button>
                            <button form="del_{{ $a->id }}" class="btn-ghost text-brand-crimson" onclick="return confirm('Remove this question?')">Remove</button>
                        </div>
                    </div>
                </form>
                <form id="del_{{ $a->id }}" method="POST" action="{{ route('admin.content.faqs.destroy', $a) }}" class="hidden">@csrf @method('DELETE')</form>
            @empty
                <div class="card"><x-empty-state icon="ph-question" title="No questions yet" body="The app shows the questions it shipped with until you add some." /></div>
            @endforelse
        </div>

        <form method="POST" action="{{ route('admin.content.faqs.store') }}" class="card h-fit space-y-4 p-6">
            @csrf
            <h2 class="heading-6 text-brand-navy">Add a question</h2>
            <x-field name="question" label="Question" required maxlength="200" placeholder="How do I change my payment method?" />
            <div><label class="label" for="answer">Answer</label><textarea id="answer" name="answer" rows="4" required maxlength="2000" class="input">{{ old('answer') }}</textarea></div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="label" for="app">App</label><select id="app" name="app" class="input">@foreach ($apps as $k => $l)<option value="{{ $k }}" @selected(old('app', $app) === $k)>{{ $l }}</option>@endforeach</select></div>
                <x-field name="sort_order" label="Order" type="number" min="0" max="9999" :value="old('sort_order', ($articles->max('sort_order') ?? 0) + 10)" required />
            </div>
            <label class="body-6 flex items-center gap-2"><input type="checkbox" name="is_published" value="1" class="size-4 accent-brand-amber" checked> Show in the app</label>
            <button class="btn-primary w-full">Add</button>
        </form>
    </div>
@endsection
