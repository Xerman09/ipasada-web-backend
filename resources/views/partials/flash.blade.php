@if (session('status'))
    <div x-data="{ show: true }" x-show="show" x-transition.opacity.duration.300ms role="status"
         class="mb-6 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900 dark:border-emerald-400/25 dark:bg-emerald-400/10 dark:text-emerald-200">
        <i class="ph-fill ph-check-circle mt-0.5 text-xl text-brand-emerald" aria-hidden="true"></i>
        <p class="body-6 flex-1">{{ session('status') }}</p>
        <button type="button" @click="show = false" class="rounded-md p-1 transition duration-300 ease-brand hover:bg-emerald-100 dark:hover:bg-emerald-400/15" aria-label="Dismiss">
            <i class="ph ph-x" aria-hidden="true"></i>
        </button>
    </div>
@endif

@if ($errors->any() && ! ($hideErrorSummary ?? false))
    <div role="alert" class="mb-6 flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-red-900 dark:border-red-400/25 dark:bg-red-400/10 dark:text-red-200">
        <i class="ph-fill ph-warning-circle mt-0.5 text-xl text-brand-crimson" aria-hidden="true"></i>
        <div class="body-6 flex-1">
            @if ($errors->count() === 1)
                {{ $errors->first() }}
            @else
                <p class="body-4 mb-1">Fix these {{ $errors->count() }} items and try again:</p>
                <ul class="list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endif
