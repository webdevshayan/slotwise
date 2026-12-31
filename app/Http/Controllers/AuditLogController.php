<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner-only audit viewer (contracts/api.md GET /audit-log, contracts/
 * booking.md "audit viewer page renders entries only for own tenant").
 * Tenant scoping rides the BelongsToTenant global scope.
 */
final class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $entries = AuditLog::query()
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(config()->integer('slotwise.audit_page_size'))
            ->withQueryString()
            ->through(fn (AuditLog $entry): array => [
                'id' => $entry->id,
                'action' => $entry->action,
                'subject_type' => $entry->subject_type,
                'subject_id' => $entry->subject_id,
                'user_id' => $entry->user_id,
                'actor' => $this->actorLabel($entry),
                'diff_json' => $entry->diff_json,
                'created_at' => $entry->created_at->toIso8601String(),
            ]);

        return Inertia::render('Dashboard/AuditLog', ['entries' => $entries]);
    }

    private function actorLabel(AuditLog $entry): string
    {
        if ($entry->user_id !== null) {
            $name = $entry->user?->name;

            return $name ?? 'system';
        }

        $kind = $entry->diff_json['_actor'] ?? null;

        return is_string($kind) ? $kind : 'system';
    }
}
