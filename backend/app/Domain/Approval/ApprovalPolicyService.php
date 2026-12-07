<?php

declare(strict_types=1);

namespace App\Domain\Approval;

use App\Domain\Tenancy\TenantContext;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MetricsCalculator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ApprovalPolicyService
{
    public function __construct(
        private readonly MetricsCalculator $metricsCalculator,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @return array{
     *     approval_enabled: bool,
     *     approval_budget_threshold: string,
     *     approval_budget_increase_amount: string,
     *     approval_budget_increase_pct: string,
     *     approval_batch_pause_threshold: int,
     * }
     */
    public function resolvePolicy(?Tenant $tenant): array
    {
        $settings = is_array($tenant?->settings) ? $tenant->settings : [];

        return [
            'approval_enabled' => (bool) ($settings['approval_enabled'] ?? true),
            'approval_budget_threshold' => $this->normalizePolicyDecimal(
                $settings['approval_budget_threshold'] ?? null,
                '1000.00',
            ),
            'approval_budget_increase_amount' => $this->normalizePolicyDecimal(
                $settings['approval_budget_increase_amount'] ?? null,
                '200.00',
            ),
            'approval_budget_increase_pct' => $this->normalizePolicyDecimal(
                $settings['approval_budget_increase_pct'] ?? null,
                '50.00',
            ),
            'approval_batch_pause_threshold' => $this->normalizePolicyInt(
                $settings['approval_batch_pause_threshold'] ?? null,
                2,
            ),
        ];
    }

    public function userSubjectToApproval(User $user, ?Tenant $tenant): bool
    {
        if ($user->is_platform_admin) {
            return false;
        }

        $policy = $this->resolvePolicy($tenant);
        if (! $policy['approval_enabled']) {
            return false;
        }

        if ($tenant instanceof Tenant) {
            $canApprove = $this->tenantContext->runInTenant((int) $tenant->id, static function () use ($user): bool {
                $user->unsetRelation('roles');
                $user->unsetRelation('permissions');

                return $user->can('approvals.manage');
            });

            return ! $canApprove;
        }

        return ! $user->can('approvals.manage');
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    public function checkBudgetIncrease(string $oldBudget, string $newBudget, array $policy): ?string
    {
        $old = $this->metricsCalculator->normalizeDecimal($oldBudget, 2);
        $new = $this->metricsCalculator->normalizeDecimal($newBudget, 2);

        if (bccomp($new, $old, 2) <= 0) {
            return null;
        }

        $delta = bcsub($new, $old, 2);
        $pct = bccomp($old, '0.00', 2) > 0
            ? $this->metricsCalculator->divide(bcmul($delta, '100', 4), $old, 2)
            : '0.00';

        $threshold = $this->normalizePolicyDecimal($policy['approval_budget_threshold'] ?? null, '1000.00');
        $increaseAmount = $this->normalizePolicyDecimal($policy['approval_budget_increase_amount'] ?? null, '200.00');
        $increasePct = $this->normalizePolicyDecimal($policy['approval_budget_increase_pct'] ?? null, '50.00');

        $breaches = [];

        if (bccomp($threshold, '0.00', 2) > 0 && bccomp($new, $threshold, 2) >= 0) {
            $breaches[] = sprintf('new budget $%s >= threshold $%s', $new, $threshold);
        }

        if (bccomp($increaseAmount, '0.00', 2) > 0 && bccomp($delta, $increaseAmount, 2) >= 0) {
            $breaches[] = sprintf('increase +$%s >= threshold +$%s', $delta, $increaseAmount);
        }

        if (
            bccomp($increasePct, '0.00', 2) > 0
            && bccomp($old, '0.00', 2) > 0
            && bccomp($pct, $increasePct, 2) >= 0
        ) {
            $breaches[] = sprintf('increase +%s%% >= threshold +%s%%', $pct, $increasePct);
        }

        if ($breaches === []) {
            return null;
        }

        return Str::limit('Budget risk policy breached: '.implode('; ', $breaches), 500, '');
    }

    private function normalizePolicyDecimal(mixed $raw, string $default): string
    {
        if ($raw === null || $raw === '' || (! is_int($raw) && ! is_float($raw) && ! is_string($raw))) {
            return $default;
        }

        try {
            $normalized = $this->metricsCalculator->normalizeDecimal($raw, 2);
        } catch (InvalidArgumentException) {
            return $default;
        }

        return bccomp($normalized, '0.00', 2) < 0 ? '0.00' : $normalized;
    }

    private function normalizePolicyInt(mixed $raw, int $default): int
    {
        if (! is_numeric($raw)) {
            return max(1, $default);
        }

        return max(1, (int) $raw);
    }
}
