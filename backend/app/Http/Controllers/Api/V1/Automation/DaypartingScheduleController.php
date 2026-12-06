<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Automation;

use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\Ads\AdScopeGuard;
use App\Domain\Audit\AuditLogger;
use App\Domain\Automation\DaypartingService;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automation\ApplyDaypartingRequest;
use App\Http\Requests\Automation\StoreDaypartingScheduleRequest;
use App\Http\Requests\Automation\UpdateDaypartingScheduleRequest;
use App\Http\Resources\Automation\DaypartingScheduleResource;
use App\Models\AdCampaign;
use App\Models\DaypartingSchedule;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\MetricsCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DaypartingScheduleController extends Controller
{
    /**
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = [
        'id',
        'name',
        'timezone',
        'mode',
        'is_enabled',
        'last_applied_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly DataScopeResolver $dataScopeResolver,
        private readonly AdScopeGuard $scopeGuard,
        private readonly DaypartingService $daypartingService,
        private readonly MetricsCalculator $metricsCalculator,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = DaypartingSchedule::query()
            ->with(['adAccount', 'campaign']);

        $keyword = $request->query('keyword');
        if (is_string($keyword) && trim($keyword) !== '') {
            $term = '%'.trim($keyword).'%';
            $query->where(static function ($sub) use ($term): void {
                $sub->where('name', 'like', $term)
                    ->orWhereHas('campaign', static function ($campaignQuery) use ($term): void {
                        $campaignQuery->where('name', 'like', $term)
                            ->orWhere('external_id', 'like', $term);
                    });
            });
        }

        $adAccountId = $request->query('ad_account_id');
        if (is_numeric($adAccountId) && (int) $adAccountId > 0) {
            $query->where('ad_account_id', (int) $adAccountId);
        }

        $campaignId = $request->query('campaign_id');
        if (is_numeric($campaignId) && (int) $campaignId > 0) {
            $query->where('campaign_id', (int) $campaignId);
        }

        $timezone = $request->query('timezone');
        if (is_string($timezone) && trim($timezone) !== '') {
            $query->where('timezone', trim($timezone));
        }

        $mode = $request->query('mode');
        if (is_string($mode) && trim($mode) !== '') {
            $query->where('mode', trim($mode));
        }

        $isEnabled = $this->parseBoolQuery($request->query('is_enabled'));
        if ($isEnabled !== null) {
            $query->where('is_enabled', $isEnabled);
        }

        $rawSortBy = is_string($request->query('sort_by')) ? trim((string) $request->query('sort_by')) : '';
        $sortBy = in_array($rawSortBy, self::SORTABLE_COLUMNS, true) ? $rawSortBy : 'id';
        $sortDir = is_string($request->query('sort_dir')) && strtolower(trim((string) $request->query('sort_dir'))) === 'asc'
            ? 'asc'
            : 'desc';

        $perPage = min(100, max(1, (int) $request->integer('per_page', 20)));
        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);

        return ApiResponse::success([
            'items' => DaypartingScheduleResource::collection($paginator->items())->resolve($request),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreDaypartingScheduleRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (int) $this->tenantContext->tenantId();
        $validated = $request->validated();

        $campaignId = (int) $validated['campaign_id'];
        $campaign = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdCampaign => AdCampaign::query()->find($campaignId),
        );

        if (! $campaign instanceof AdCampaign) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to current tenant', 422);
        }

        if (! $this->scopeGuard->allowsCampaign($user, $campaign)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        if (isset($validated['ad_account_id']) && (int) $validated['ad_account_id'] !== (int) $campaign->ad_account_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Ad account does not match selected campaign', 422);
        }

        $mode = $this->daypartingService->validateMode((string) $validated['mode']);
        $timezone = $this->daypartingService->validateTimezone((string) $validated['timezone']);

        $duplicateExists = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => DaypartingSchedule::query()
                ->where('tenant_id', $tenantId)
                ->where('campaign_id', $campaignId)
                ->where('mode', $mode)
                ->exists(),
        );

        if ($duplicateExists) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'A dayparting schedule already exists for this campaign and mode.',
                409,
            );
        }

        $normalizedMatrix = $this->daypartingService->normalizeHourlyMatrix($validated['hourly_matrix']);

        $baseDailyBudget = null;
        if (array_key_exists('base_daily_budget', $validated) && $validated['base_daily_budget'] !== null && $validated['base_daily_budget'] !== '') {
            $baseDailyBudget = $this->metricsCalculator->normalizeDecimal($validated['base_daily_budget'], 2);
        } elseif ($mode === 'budget_pacing') {
            $baseDailyBudget = $this->metricsCalculator->normalizeDecimal((string) $campaign->daily_budget, 2);
        }

        /** @var DaypartingSchedule $schedule */
        $schedule = DaypartingSchedule::query()->create([
            'tenant_id' => $tenantId,
            'ad_account_id' => (int) $campaign->ad_account_id,
            'campaign_id' => $campaignId,
            'name' => $validated['name'] ?? sprintf('%s (%s)', $campaign->name, $mode),
            'timezone' => $timezone,
            'mode' => $mode,
            'hourly_matrix' => $normalizedMatrix,
            'base_daily_budget' => $baseDailyBudget,
            'is_enabled' => (bool) ($validated['is_enabled'] ?? true),
        ]);

        $this->daypartingService->syncCampaignFlag($campaign);

        $schedule->load(['adAccount', 'campaign']);

        $this->auditLogger->log(
            module: 'automation',
            action: 'create_dayparting_schedule',
            auditableType: DaypartingSchedule::class,
            auditableId: $schedule->id,
            after: $schedule->toArray(),
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success((new DaypartingScheduleResource($schedule))->resolve($request), 'ok', 201);
    }

    public function show(Request $request, string $daypartingSchedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedSchedule($user, $daypartingSchedule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        return ApiResponse::success((new DaypartingScheduleResource($resolved))->resolve($request));
    }

    public function update(UpdateDaypartingScheduleRequest $request, string $daypartingSchedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedSchedule($user, $daypartingSchedule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantId = (int) $resolved->tenant_id;
        $validated = $request->validated();
        $before = $resolved->toArray();
        $oldCampaignId = (int) $resolved->campaign_id;

        $targetCampaign = $resolved->campaign;
        $targetCampaignId = (int) ($validated['campaign_id'] ?? $resolved->campaign_id);

        if ($targetCampaignId !== $oldCampaignId || ! $targetCampaign instanceof AdCampaign) {
            $targetCampaign = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdCampaign => AdCampaign::query()->find($targetCampaignId),
            );

            if (! $targetCampaign instanceof AdCampaign) {
                return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Selected campaign does not belong to current tenant', 422);
            }

            if (! $this->scopeGuard->allowsCampaign($user, $targetCampaign)) {
                return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
            }
        }

        if (isset($validated['ad_account_id']) && (int) $validated['ad_account_id'] !== (int) $targetCampaign->ad_account_id) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, 'Ad account does not match selected campaign', 422);
        }

        $targetMode = isset($validated['mode'])
            ? $this->daypartingService->validateMode((string) $validated['mode'])
            : (string) $resolved->mode;

        $duplicateExists = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): bool => DaypartingSchedule::query()
                ->where('tenant_id', $tenantId)
                ->where('campaign_id', $targetCampaignId)
                ->where('mode', $targetMode)
                ->where('id', '!=', (int) $resolved->id)
                ->exists(),
        );

        if ($duplicateExists) {
            return ApiResponse::error(
                ApiResponse::CODE_CONFLICT,
                'Another dayparting schedule already exists for this campaign and mode.',
                409,
            );
        }

        $updates = [
            'ad_account_id' => (int) $targetCampaign->ad_account_id,
            'campaign_id' => $targetCampaignId,
            'mode' => $targetMode,
        ];

        if (array_key_exists('name', $validated)) {
            $updates['name'] = $validated['name'];
        }

        if (isset($validated['timezone'])) {
            $updates['timezone'] = $this->daypartingService->validateTimezone((string) $validated['timezone']);
        }

        if (array_key_exists('hourly_matrix', $validated)) {
            $updates['hourly_matrix'] = $this->daypartingService->normalizeHourlyMatrix($validated['hourly_matrix']);
        }

        if (array_key_exists('base_daily_budget', $validated)) {
            $updates['base_daily_budget'] = ($validated['base_daily_budget'] === null || $validated['base_daily_budget'] === '')
                ? null
                : $this->metricsCalculator->normalizeDecimal($validated['base_daily_budget'], 2);
        }

        if (array_key_exists('is_enabled', $validated)) {
            $updates['is_enabled'] = (bool) $validated['is_enabled'];
        }

        $resolved->forceFill($updates)->save();
        $fresh = $resolved->fresh(['adAccount', 'campaign']) ?? $resolved;

        $this->daypartingService->syncCampaignFlag($targetCampaign);
        if ($oldCampaignId !== $targetCampaignId) {
            $oldCampaign = $this->dataScopeResolver->withoutAdDataScope(
                static fn (): ?AdCampaign => AdCampaign::query()->find($oldCampaignId),
            );
            if ($oldCampaign instanceof AdCampaign) {
                $this->daypartingService->syncCampaignFlag($oldCampaign);
            }
        }

        $this->auditLogger->log(
            module: 'automation',
            action: 'update_dayparting_schedule',
            auditableType: DaypartingSchedule::class,
            auditableId: $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success((new DaypartingScheduleResource($fresh))->resolve($request));
    }

    public function destroy(Request $request, string $daypartingSchedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedSchedule($user, $daypartingSchedule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $before = $resolved->toArray();
        $id = (int) $resolved->id;
        $tenantId = (int) $resolved->tenant_id;
        $campaignId = (int) $resolved->campaign_id;

        $resolved->delete();

        $campaign = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?AdCampaign => AdCampaign::query()->find($campaignId),
        );
        if ($campaign instanceof AdCampaign) {
            $this->daypartingService->syncCampaignFlag($campaign);
        }

        $this->auditLogger->log(
            module: 'automation',
            action: 'delete_dayparting_schedule',
            auditableType: DaypartingSchedule::class,
            auditableId: $id,
            before: $before,
            actorType: 'human',
            tenantId: $tenantId,
            actor: $user,
        );

        return ApiResponse::success(null, 'ok');
    }

    public function apply(ApplyDaypartingRequest $request, string $daypartingSchedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $resolved = $this->findScopedSchedule($user, $daypartingSchedule);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $validated = $request->validated();

        $dayOfWeek = array_key_exists('day_of_week', $validated) && $validated['day_of_week'] !== null && $validated['day_of_week'] !== ''
            ? $this->daypartingService->resolveDayOfWeekIndex($validated['day_of_week'])
            : null;

        $hour = array_key_exists('hour', $validated) && $validated['hour'] !== null
            ? (int) $validated['hour']
            : null;

        $simulatedAt = isset($validated['simulated_at']) && is_string($validated['simulated_at']) && trim($validated['simulated_at']) !== ''
            ? CarbonImmutable::parse(trim($validated['simulated_at']))
            : null;

        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $force = (bool) ($validated['force'] ?? false);

        try {
            $result = $this->daypartingService->applySchedule(
                schedule: $resolved,
                dayOfWeek: $dayOfWeek,
                hour: $hour,
                simulatedAt: $simulatedAt,
                dryRun: $dryRun,
                force: $force,
                actor: $user,
            );
        } catch (PlatformRateLimitException $e) {
            return ApiResponse::error(ApiResponse::CODE_RATE_LIMITED, $e->getMessage(), 429);
        } catch (PlatformSyncException $e) {
            return ApiResponse::error(ApiResponse::CODE_VALIDATION_ERROR, $e->getMessage(), 422);
        }

        if (isset($result['schedule']) && $result['schedule'] instanceof DaypartingSchedule) {
            $result['schedule'] = (new DaypartingScheduleResource($result['schedule']))->resolve($request);
        }

        return ApiResponse::success($result);
    }

    private function findScopedSchedule(User $user, string $rawId): DaypartingSchedule|JsonResponse
    {
        if (! ctype_digit($rawId) || (int) $rawId <= 0) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Dayparting schedule not found', 404);
        }

        $id = (int) $rawId;

        $record = $this->dataScopeResolver->withoutAdDataScope(
            static fn (): ?DaypartingSchedule => DaypartingSchedule::query()
                ->with(['adAccount', 'campaign'])
                ->find($id),
        );

        if (! $record instanceof DaypartingSchedule) {
            return ApiResponse::error(ApiResponse::CODE_NOT_FOUND, 'Dayparting schedule not found', 404);
        }

        if (! $this->scopeGuard->allowsDaypartingSchedule($user, $record)) {
            return ApiResponse::error(ApiResponse::CODE_FORBIDDEN, 'Insufficient data scope', 403);
        }

        return $record;
    }

    private function parseBoolQuery(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_numeric($raw)) {
            return (int) $raw === 1;
        }
        if (is_string($raw)) {
            $lower = strtolower(trim($raw));
            if (in_array($lower, ['true', '1', 'yes'], true)) {
                return true;
            }
            if (in_array($lower, ['false', '0', 'no'], true)) {
                return false;
            }
        }

        return null;
    }
}
