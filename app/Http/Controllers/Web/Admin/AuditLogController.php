<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemActivityLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only viewer for the immutable audit trail.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): View
    {
        $logs = SystemActivityLog::with('user:id,full_name,role')
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', $a))
            ->when($request->query('model'), fn ($q, $m) => $q->where('model_type', 'App\\Models\\'.$m))
            ->latest()
            ->paginate(30)
            ->withQueryString();

        return view('admin.audit.index', [
            'logs' => $logs,
            'actions' => SystemActivityLog::distinct()->orderBy('action')->pluck('action'),
            'models' => SystemActivityLog::whereNotNull('model_type')->distinct()->pluck('model_type')
                ->map(fn ($m) => class_basename($m))->sort()->values(),
        ]);
    }
}
