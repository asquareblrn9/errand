<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAuditLogController extends Controller
{
    /**
     * Platform audit trail, newest first.
     *
     * GET /admin/audit-logs?action=user.&user_id=&page=&per_page=
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::with('user:id,name,email')->orderByDesc('created_at');

        if (! empty($validated['action'])) {
            // Prefix match: "user." finds user.login, user.registered, ...
            $query->where('action', 'like', addcslashes($validated['action'], '%_\\').'%');
        }
        if (! empty($validated['user_id'])) {
            $query->where('user_id', $validated['user_id']);
        }

        $logs = $query->paginate((int) ($validated['per_page'] ?? 30));

        return response()->json([
            'success' => true,
            'data' => $logs->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'user' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name, 'email' => $log->user->email] : null,
                'model_type' => $log->model_type ? class_basename($log->model_type) : null,
                'model_id' => $log->model_id,
                'ip_address' => $log->ip_address,
                'metadata' => $log->metadata,
                'created_at' => $log->created_at?->toISOString(),
            ]),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }
}
