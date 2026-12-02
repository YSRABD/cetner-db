<?php

namespace App\Modules\Audit\Http\Resources;

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Support\AuditEvents;
use App\Modules\Identity\Http\Resources\StaffUserSummaryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An audit event. Where it came from (`ip`, `device`) is shown to `audit.view` only, and is null for
 * `audit.view_related` (D-057).
 *
 * @mixin AuditEvent
 */
class AuditEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $whereFrom = (bool) $request->user()?->hasPermission('audit.view');

        return [
            'id' => $this->id,
            'event' => $this->event,
            'event_label' => AuditEvents::label($this->event),
            'category' => $this->category,
            'actor' => $this->actor ? new StaffUserSummaryResource($this->actor) : null,
            'context' => (object) $this->context,
            'ip' => $whereFrom ? $this->ip : null,
            /** The device the action came from (from Step 8.3): its id and label. */
            'device' => $whereFrom && $this->device_id !== null ? [
                'id' => $this->device_id,
                'label' => $this->device?->label,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
