<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Domain\Tenancy\DataScopeResolver;
use App\Models\AdAccount;
use App\Models\AdGroup;
use App\Models\AdKeyword;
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
                $builder->whereIn($accountCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('store_id', $scope->storeIds);
                });
            }

            if (! isset($columns['platform_id']) && $scope->platformIds !== []) {
                $builder->whereIn($accountCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('platform_id', $scope->platformIds);
                });
            }

            if ($scope->campaignIds !== [] && ! isset($columns['campaign_id'])) {
                $builder->whereIn($accountCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('ad_account_id')
                        ->from('ad_campaigns')
                        ->whereNull('deleted_at')
                        ->whereIn('id', $scope->campaignIds);
                });
            }

            if ($scope->skuList !== [] && ! isset($columns['sku']) && ! isset($columns['campaign_id'])) {
                if ($model instanceof AdAccount && isset($columns['store_id'])) {
                    $storeCol = $model->qualifyColumn($columns['store_id']);
                    $builder->where(static function (Builder $sub) use ($accountCol, $storeCol, $scope): void {
                        $sub->whereIn($accountCol, static function (QueryBuilder $itemSub) use ($scope): void {
                            $itemSub->select('ad_account_id')
                                ->from('ad_items')
                                ->whereNull('deleted_at')
                                ->whereIn('sku', $scope->skuList);
                        })->orWhereIn($storeCol, static function (QueryBuilder $prodSub) use ($scope): void {
                            $prodSub->select('store_id')
                                ->from('catalog_products')
                                ->whereIn('sku', $scope->skuList);
                        });
                    });
                } else {
                    $builder->where(static function (Builder $sub) use ($accountCol, $scope): void {
                        $sub->whereIn($accountCol, static function (QueryBuilder $itemSub) use ($scope): void {
                            $itemSub->select('ad_account_id')
                                ->from('ad_items')
                                ->whereNull('deleted_at')
                                ->whereIn('sku', $scope->skuList);
                        })->orWhereIn($accountCol, static function (QueryBuilder $accSub) use ($scope): void {
                            $accSub->select('id')
                                ->from('ad_accounts')
                                ->whereNull('deleted_at')
                                ->whereIn('store_id', static function (QueryBuilder $prodSub) use ($scope): void {
                                    $prodSub->select('store_id')
                                        ->from('catalog_products')
                                        ->whereIn('sku', $scope->skuList);
                                });
                        });
                    });
                }
            }
        } elseif (isset($columns['store_id'])) {
            $storeCol = $model->qualifyColumn($columns['store_id']);

            if ($scope->storeIds !== []) {
                $builder->whereIn($storeCol, $scope->storeIds);
            }

            if (! isset($columns['platform_id']) && $scope->platformIds !== []) {
                $builder->whereIn($storeCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('id')
                        ->from('stores')
                        ->whereNull('deleted_at')
                        ->whereIn('platform_id', $scope->platformIds);
                });
            }

            if ($scope->adAccountIds !== [] && (! $model instanceof Store || $scope->storeIds === [])) {
                $builder->whereIn($storeCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('store_id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('id', $scope->adAccountIds);
                });
            }

            if ($scope->campaignIds !== []) {
                $builder->whereIn($storeCol, static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('store_id')
                        ->from('ad_accounts')
                        ->whereNull('deleted_at')
                        ->whereIn('id', static function (QueryBuilder $cmpSub) use ($scope): void {
                            $cmpSub->select('ad_account_id')
                                ->from('ad_campaigns')
                                ->whereNull('deleted_at')
                                ->whereIn('id', $scope->campaignIds);
                        });
                });
            }

            if ($scope->skuList !== [] && ! isset($columns['sku'])) {
                $builder->where(static function (Builder $sub) use ($storeCol, $scope): void {
                    $sub->whereIn($storeCol, static function (QueryBuilder $prodSub) use ($scope): void {
                        $prodSub->select('store_id')
                            ->from('catalog_products')
                            ->whereIn('sku', $scope->skuList);
                    })->orWhereIn($storeCol, static function (QueryBuilder $accSub) use ($scope): void {
                        $accSub->select('store_id')
                            ->from('ad_accounts')
                            ->whereNull('deleted_at')
                            ->whereIn('id', static function (QueryBuilder $itemSub) use ($scope): void {
                                $itemSub->select('ad_account_id')
                                    ->from('ad_items')
                                    ->whereNull('deleted_at')
                                    ->whereIn('sku', $scope->skuList);
                            });
                    });
                });
            }
        }

        if (isset($columns['campaign_id']) && $scope->campaignIds !== []) {
            $builder->whereIn($model->qualifyColumn($columns['campaign_id']), $scope->campaignIds);
        }

        if (isset($columns['sku']) && $scope->skuList !== []) {
            $builder->whereIn($model->qualifyColumn($columns['sku']), $scope->skuList);
        } elseif ($scope->skuList !== []) {
            if ($model instanceof AdGroup) {
                $builder->whereIn($model->qualifyColumn('id'), static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('ad_group_id')
                        ->from('ad_items')
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            } elseif ($model instanceof AdKeyword) {
                $builder->whereIn($model->qualifyColumn('ad_group_id'), static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('ad_group_id')
                        ->from('ad_items')
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            } elseif (isset($columns['campaign_id'])) {
                $builder->whereIn($model->qualifyColumn($columns['campaign_id']), static function (QueryBuilder $sub) use ($scope): void {
                    $sub->select('campaign_id')
                        ->from('ad_items')
                        ->whereNull('deleted_at')
                        ->whereIn('sku', $scope->skuList);
                });
            }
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
