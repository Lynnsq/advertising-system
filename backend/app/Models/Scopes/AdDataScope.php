<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Domain\Tenancy\DataScopeResolver;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;

class AdDataScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $resolver = app(DataScopeResolver::class);

        if ($resolver->isBypassed()) {
            return;
        }

        $user = $this->resolveAuthenticatedUser();

        if (! $user instanceof User) {
            return;
        }

        if ($user->is_platform_admin) {
            return;
        }

        $scope = $resolver->resolveForUser($user);

        if ($scope->isAll()) {
            return;
        }

        if (
            $scope->platformIds === []
            && $scope->storeIds === []
            && $scope->adAccountIds === []
            && $scope->skuList === []
            && $scope->campaignIds === []
        ) {
            $builder->whereRaw('1 = 0');

            return;
        }

        /** @var array<string, string> $columns */
        $columns = method_exists($model, 'adDataScopeColumns')
            ? $model->adDataScopeColumns()
            : [];

        if (isset($columns['platform_id']) && $scope->platformIds !== []) {
            $builder->whereIn($model->qualifyColumn($columns['platform_id']), $scope->platformIds);
        }

        if (isset($columns['ad_account_id'])) {
            $accountCol = $model->qualifyColumn($columns['ad_account_id']);

            if ($scope->adAccountIds !== []) {
                $builder->whereIn($accountCol, $scope->adAccountIds);
            }

            if (isset($columns['store_id']) && $scope->storeIds !== []) {
                $builder->whereIn($model->qualifyColumn($columns['store_id']), $scope->storeIds);
            } elseif (! isset($columns['store_id']) && $scope->storeIds !== []) {
                $builder->whereIn($accountCol, function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('store_id', $scope->storeIds);
                });
            }

            if (! isset($columns['platform_id']) && $scope->platformIds !== []) {
                $builder->whereIn($accountCol, function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('platform_id', $scope->platformIds);
                });
            }
        } elseif (isset($columns['store_id'])) {
            $storeCol = $model->qualifyColumn($columns['store_id']);

            if ($scope->storeIds !== []) {
                $builder->whereIn($storeCol, $scope->storeIds);
            }

            if (! isset($columns['platform_id']) && $scope->platformIds !== []) {
                $builder->whereIn($storeCol, function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('stores')
                        ->whereNull('deleted_at')
                        ->whereIn('platform_id', $scope->platformIds);
                });
            }

            if ($scope->adAccountIds !== [] && (! $model instanceof Store || $scope->storeIds === [])) {
                $builder->whereIn($storeCol, function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('store_id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('id', $scope->adAccountIds);
                });
            }
        }

        if (isset($columns['campaign_id']) && $scope->campaignIds !== []) {
            $builder->whereIn($model->qualifyColumn($columns['campaign_id']), $scope->campaignIds);
        }

        if (isset($columns['sku']) && $scope->skuList !== []) {
            $builder->whereIn($model->qualifyColumn($columns['sku']), $scope->skuList);
        }
    }

    private function resolveAuthenticatedUser(): ?User
    {
        if (auth()->hasUser()) {
            $user = auth()->user();

            return $user instanceof User ? $user : null;
        }

        if (auth('sanctum')->hasUser()) {
            $user = auth('sanctum')->user();

            return $user instanceof User ? $user : null;
        }

        return null;
    }
}
