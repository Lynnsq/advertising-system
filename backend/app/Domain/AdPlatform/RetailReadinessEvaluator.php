<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform;

use App\Models\CatalogProduct;
use App\Support\MetricsCalculator;

class RetailReadinessEvaluator
{
    public function __construct(
        private readonly MetricsCalculator $metrics,
    ) {}

    /**
     * @param  CatalogProduct|array<string, mixed>  $productData
     * @return array{
     *     level: 'green'|'yellow'|'red',
     *     retail_ready: bool,
     *     search_ingrid_eligible: bool,
     *     checks: list<array{
     *         key: string,
     *         passed: bool,
     *         status: 'pass'|'warn'|'fail',
     *         code: string,
     *         reason_code: string,
     *         label_en: string,
     *         label_zh: string,
     *         message: string,
     *         message_en: string,
     *         message_zh: string,
     *         details: array<string, mixed>,
     *     }>,
     *     warnings: list<string>,
     *     product_id?: int,
     *     item_id?: string,
     *     sku?: string,
     * }
     */
    public function evaluate(CatalogProduct|array $productData): array
    {
        $data = $productData instanceof CatalogProduct ? $productData->toArray() : $productData;

        $stockStatus = strtolower(trim((string) ($data['stock_status'] ?? '')));
        $hasBuyBox = filter_var($data['has_buy_box'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $rawRank = $data['organic_rank'] ?? null;
        $organicRank = (is_int($rawRank) || (is_string($rawRank) && preg_match('/^\d+$/', trim($rawRank)) === 1))
            ? (int) $rawRank
            : null;
        $categoryMatch = filter_var($data['category_match'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $rating = $this->metrics->normalizeDecimal($this->scalarOrNull($data['rating'] ?? '0'), 2);
        $reviewCount = (int) ($data['review_count'] ?? 0);
        $listingScore = (int) ($data['listing_score'] ?? 0);

        // Check 1: Stock & Buy Box
        $inStock = $stockStatus === 'in_stock';
        $check1Passed = $inStock && $hasBuyBox;
        [$check1Code, $check1En, $check1Zh] = match (true) {
            $check1Passed => [
                'BUY_BOX_AND_STOCK_READY',
                'Product is in stock and owns the Buy Box.',
                '商品有货且持有 Buy Box，具备投放条件。',
            ],
            ! $inStock && ! $hasBuyBox => [
                'OUT_OF_STOCK_AND_NO_BUY_BOX',
                'No Buy Box ownership and product is not in stock; ads will receive zero impressions.',
                '商品非有货状态且丢失 Buy Box，广告将无法获得曝光。',
            ],
            ! $inStock => [
                'STOCK_NOT_IN_STOCK',
                sprintf('Product stock status is "%s" (requires in_stock).', $stockStatus !== '' ? $stockStatus : 'unknown'),
                sprintf('商品库存状态为 "%s"（需为 in_stock 才可稳定投放）。', $stockStatus !== '' ? $stockStatus : 'unknown'),
            ],
            default => [
                'NO_BUY_BOX',
                'Product does not currently hold the Buy Box; Sponsored Products will not serve.',
                '当前未持有 Buy Box，赞助商品广告将无曝光。',
            ],
        };

        // Check 2: Top 128 organic rank & category match (Search In-grid gate)
        $rankEligible = $organicRank !== null && $organicRank >= 1 && $organicRank <= 128;
        $check2Passed = $rankEligible && $categoryMatch;
        [$check2Code, $check2En, $check2Zh] = match (true) {
            $check2Passed => [
                'TOP_128_ELIGIBLE',
                sprintf('Organic rank #%d (<= 128) and category match confirmed for Search In-grid.', (int) $organicRank),
                sprintf('自然搜索排名第 %d 位（<= 128）且类目匹配，满足 Search In-grid 准入条件。', (int) $organicRank),
            ],
            $organicRank === null && ! $categoryMatch => [
                'RANK_MISSING_AND_CATEGORY_MISMATCH',
                'Organic rank is unavailable and category does not match Search In-grid eligibility.',
                '缺少自然搜索排名且类目不匹配，暂不满足 Search In-grid 准入条件。',
            ],
            $organicRank === null => [
                'ORGANIC_RANK_MISSING',
                'Organic search rank is missing; Top 128 Search In-grid eligibility cannot be confirmed.',
                '暂无自然搜索排名，无法确认 Search In-grid 前 128 名准入资格。',
            ],
            ! $rankEligible && ! $categoryMatch => [
                'RANK_ABOVE_128_AND_CATEGORY_MISMATCH',
                sprintf('Organic rank #%d exceeds Top 128 and category match is false.', $organicRank),
                sprintf('自然搜索排名第 %d 位（未进前 128）且类目不匹配，不满足 Search In-grid 准入条件。', $organicRank),
            ],
            ! $rankEligible => [
                'ORGANIC_RANK_ABOVE_128',
                sprintf('Organic rank #%d is outside Top 128; ineligible for Search In-grid.', $organicRank),
                sprintf('自然搜索排名第 %d 位（未进入前 128），不满足 Search In-grid 准入条件。', $organicRank),
            ],
            default => [
                'CATEGORY_MISMATCH',
                'Product category does not match target search category for Search In-grid.',
                '商品类目与搜索广告类目不匹配，不满足 Search In-grid 准入条件。',
            ],
        };

        // Check 3: Retail Readiness quality thresholds
        $ratingOk = bccomp($rating, '3.50', 2) >= 0;
        $reviewCountOk = $reviewCount >= 10;
        $listingScoreOk = $listingScore >= 80;
        $check3Passed = $ratingOk && $reviewCountOk && $listingScoreOk;

        $qualityFailuresEn = [];
        $qualityFailuresZh = [];
        if (! $ratingOk) {
            $qualityFailuresEn[] = "rating {$rating} < 3.50";
            $qualityFailuresZh[] = "评分 {$rating} < 3.50";
        }
        if (! $reviewCountOk) {
            $qualityFailuresEn[] = "reviews {$reviewCount} < 10";
            $qualityFailuresZh[] = "评论数 {$reviewCount} < 10";
        }
        if (! $listingScoreOk) {
            $qualityFailuresEn[] = "listing score {$listingScore} < 80";
            $qualityFailuresZh[] = "Listing 完整度 {$listingScore} < 80";
        }

        if ($check3Passed) {
            $check3Code = 'QUALITY_READY';
            $check3En = sprintf('Retail readiness quality passed (rating %s, %d reviews, listing score %d).', $rating, $reviewCount, $listingScore);
            $check3Zh = sprintf('零售就绪度达标（评分 %s，评论 %d 条，Listing 完整度 %d 分）。', $rating, $reviewCount, $listingScore);
        } else {
            $check3Code = 'QUALITY_THRESHOLD_NOT_MET';
            $check3En = 'Retail readiness quality below threshold: '.implode(', ', $qualityFailuresEn).'.';
            $check3Zh = '零售就绪度未达标：'.implode('，', $qualityFailuresZh).'。';
        }

        $level = match (true) {
            ! $check1Passed => 'red',
            $check2Passed && $check3Passed => 'green',
            default => 'yellow',
        };

        $retailReady = $check1Passed && $check2Passed && $check3Passed;
        $searchIngridEligible = $check1Passed && $check2Passed;

        $checks = [
            [
                'key' => 'buy_box_and_stock',
                'passed' => $check1Passed,
                'status' => $check1Passed ? 'pass' : 'fail',
                'code' => $check1Code,
                'reason_code' => $check1Code,
                'label_en' => 'Buy Box & Inventory',
                'label_zh' => 'Buy Box 与库存状态',
                'message' => $check1En,
                'message_en' => $check1En,
                'message_zh' => $check1Zh,
                'details' => [
                    'stock_status' => $stockStatus,
                    'has_buy_box' => $hasBuyBox,
                ],
            ],
            [
                'key' => 'top_128_eligibility',
                'passed' => $check2Passed,
                'status' => $check2Passed ? 'pass' : 'warn',
                'code' => $check2Code,
                'reason_code' => $check2Code,
                'label_en' => 'Top 128 Search In-grid',
                'label_zh' => '自然排名 Top 128 准入',
                'message' => $check2En,
                'message_en' => $check2En,
                'message_zh' => $check2Zh,
                'details' => [
                    'organic_rank' => $organicRank,
                    'category_match' => $categoryMatch,
                ],
            ],
            [
                'key' => 'retail_readiness_quality',
                'passed' => $check3Passed,
                'status' => $check3Passed ? 'pass' : 'warn',
                'code' => $check3Code,
                'reason_code' => $check3Code,
                'label_en' => 'Listing & Review Quality',
                'label_zh' => '评分、评论与 Listing 质量',
                'message' => $check3En,
                'message_en' => $check3En,
                'message_zh' => $check3Zh,
                'details' => [
                    'rating' => $rating,
                    'review_count' => $reviewCount,
                    'listing_score' => $listingScore,
                    'rating_ok' => $ratingOk,
                    'review_count_ok' => $reviewCountOk,
                    'listing_score_ok' => $listingScoreOk,
                ],
            ],
        ];

        $warnings = [];
        foreach ($checks as $check) {
            if (! $check['passed']) {
                $warnings[] = $check['message_en'];
            }
        }

        $result = [
            'level' => $level,
            'retail_ready' => $retailReady,
            'search_ingrid_eligible' => $searchIngridEligible,
            'checks' => $checks,
            'warnings' => $warnings,
        ];

        if (isset($data['id']) && is_numeric($data['id'])) {
            $result['product_id'] = (int) $data['id'];
        }
        if (isset($data['item_id']) && is_string($data['item_id'])) {
            $result['item_id'] = $data['item_id'];
        }
        if (isset($data['sku']) && is_string($data['sku'])) {
            $result['sku'] = $data['sku'];
        }

        return $result;
    }

    private function scalarOrNull(mixed $value): int|float|string|null
    {
        if (is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return $value;
        }

        return '0';
    }
}
