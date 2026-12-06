<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use App\Domain\Tenancy\TenantContext;
use App\Models\AdAccount;
use App\Models\AdEventAnnotation;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EventAnnotationRecorder
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  array<string, mixed>|null  $detail
     */
    public function record(
        ?int $accountId,
        string $entityType,
        int|string|null $entityId,
        string $eventType,
        string $title,
        ?array $detail = null,
        ?string $actorName = null,
        ?int $tenantId = null,
        CarbonInterface|string|null $eventAt = null,
        ?string $timezone = null,
    ): ?AdEventAnnotation {
        if ($accountId === null || $accountId <= 0) {
            return null;
        }

        $trimmedEntityType = trim($entityType);
        $trimmedEventType = trim($eventType);
        $trimmedTitle = trim($title);

        if ($trimmedEntityType === '' || $trimmedEventType === '' || $trimmedTitle === '') {
            return null;
        }

        $account = null;
        if ($tenantId === null || $timezone === null) {
            $account = AdAccount::withoutGlobalScopes()
                ->select(['id', 'tenant_id', 'timezone'])
                ->find($accountId);
        }

        $request = app()->bound('request') ? app('request') : null;
        $request = $request instanceof Request ? $request : null;
        $requestUser = $request?->user();
        $resolvedUser = $requestUser instanceof User ? $requestUser : null;

        $resolvedTenantId = $tenantId
            ?? ($account !== null ? (int) $account->tenant_id : null)
            ?? ($this->tenantContext->hasTenant() ? $this->tenantContext->tenantId() : null)
            ?? ($resolvedUser !== null && $resolvedUser->tenant_id !== null ? (int) $resolvedUser->tenant_id : null);

        if ($resolvedTenantId === null || $resolvedTenantId <= 0) {
            return null;
        }

        $resolvedActorName = $actorName !== null && trim($actorName) !== ''
            ? trim($actorName)
            : ($resolvedUser instanceof User ? $resolvedUser->name : 'System');

        $resolvedTimezone = $this->resolveTimezone($timezone, $account?->timezone, $resolvedTenantId);

        $utcEventAt = match (true) {
            $eventAt instanceof CarbonInterface => Carbon::instance($eventAt)->setTimezone('UTC'),
            is_string($eventAt) && trim($eventAt) !== '' => Carbon::parse($eventAt, 'UTC')->setTimezone('UTC'),
            default => Carbon::now('UTC'),
        };

        $eventDate = $utcEventAt->copy()->setTimezone($resolvedTimezone)->format('Y-m-d');
        $resolvedEntityId = is_numeric($entityId) && (int) $entityId > 0 ? (int) $entityId : null;

        $attributes = array_filter([
            'tenant_id' => $resolvedTenantId,
            'account_id' => $accountId,
            'entity_type' => $trimmedEntityType,
            'entity_id' => $resolvedEntityId,
            'event_date' => $eventDate,
            'event_at' => $utcEventAt,
            'event_type' => $trimmedEventType,
            'title' => $trimmedTitle,
            'detail' => $detail,
            'actor_name' => $resolvedActorName,
        ], static fn (mixed $value): bool => $value !== null);

        return AdEventAnnotation::query()->create($attributes);
    }

    private function resolveTimezone(?string $explicitTimezone, ?string $accountTimezone, int $tenantId): string
    {
        $candidates = [
            $explicitTimezone,
            $accountTimezone,
            $this->tenantContext->tenant()?->default_timezone,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '' && in_array(trim($candidate), DateTimeZone::listIdentifiers(), true)) {
                return trim($candidate);
            }
        }

        $tenantTimezone = Tenant::query()->where('id', $tenantId)->value('default_timezone');
        if (is_string($tenantTimezone) && trim($tenantTimezone) !== '' && in_array(trim($tenantTimezone), DateTimeZone::listIdentifiers(), true)) {
            return trim($tenantTimezone);
        }

        return 'UTC';
    }
}
