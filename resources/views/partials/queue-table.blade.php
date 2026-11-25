{{--
    Live FIFO table rendered by the Alpine `queueBoard` component.
    Expects: rows (array) in Alpine scope. Optional: $showToda (bool), $actions (bool, TODA president controls).
--}}
<div class="overflow-x-auto">
    <table class="w-full min-w-[640px]">
        <thead class="bg-slate-50">
            <tr>
                <th scope="col" class="table-head w-16">Pos.</th>
                <th scope="col" class="table-head">Driver</th>
                <th scope="col" class="table-head">Body no.</th>
                @if ($showToda ?? true)<th scope="col" class="table-head">TODA</th>@endif
                <th scope="col" class="table-head">Terminal</th>
                <th scope="col" class="table-head">Status</th>
                <th scope="col" class="table-head">Heartbeat</th>
                @if ($actions ?? false)<th scope="col" class="table-head text-right">Manage</th>@endif
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            <template x-for="row in {{ $rowsExpr ?? 'rows' }}" :key="row.id">
                <tr class="transition duration-300 ease-brand hover:bg-slate-50">
                    <td class="table-cell">
                        <span class="caption-3 inline-flex size-8 items-center justify-center rounded-lg font-mono"
                              :class="row.position === 1 ? 'bg-brand-amber text-brand-navy' : 'bg-slate-100 text-slate-700'" x-text="'#' + row.position"></span>
                    </td>
                    <td class="table-cell"><span class="body-5 text-brand-navy" x-text="row.driver_name"></span></td>
                    <td class="table-cell font-mono whitespace-nowrap" x-text="row.body_number"></td>
                    @if ($showToda ?? true)<td class="table-cell" x-text="row.toda_code"></td>@endif
                    <td class="table-cell" x-text="row.terminal_name"></td>
                    <td class="table-cell">
                        <span class="caption-3 rounded-full px-2 py-0.5" :class="row.status === 'OFFERED' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'"
                              x-text="row.status === 'OFFERED' ? 'Offered' : 'Waiting'"></span>
                    </td>
                    <td class="table-cell">
                        <span class="inline-flex items-center gap-2" :class="row.is_stale ? 'text-brand-crimson' : 'text-slate-600'">
                            <span class="size-2 rounded-full" :class="row.is_stale ? 'bg-brand-crimson' : 'bg-brand-emerald'"></span>
                            <span x-text="row.heartbeat_label"></span>
                        </span>
                    </td>
                    @if ($actions ?? false)
                        <td class="table-cell text-right">
                            <div class="inline-flex gap-1">
                                <button type="button" class="btn-ghost px-2" title="Move up" @click="openManage(row, 'up')"><i class="ph ph-arrow-up" aria-hidden="true"></i><span class="sr-only">Move up</span></button>
                                <button type="button" class="btn-ghost px-2" title="Move down" @click="openManage(row, 'down')"><i class="ph ph-arrow-down" aria-hidden="true"></i><span class="sr-only">Move down</span></button>
                                <button type="button" class="btn-ghost px-2 text-brand-crimson" title="Remove from queue" @click="openManage(row, 'remove')"><i class="ph ph-user-minus" aria-hidden="true"></i><span class="sr-only">Remove</span></button>
                            </div>
                        </td>
                    @endif
                </tr>
            </template>
        </tbody>
    </table>
    <template x-if="{{ $rowsExpr ?? 'rows' }}.length === 0">
        <x-empty-state icon="ph-queue" title="No drivers in queue" body="Drivers appear here the moment they check in inside a terminal geofence." />
    </template>
</div>
