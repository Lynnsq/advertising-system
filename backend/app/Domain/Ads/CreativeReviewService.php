<?php

declare(strict_types=1);

namespace App\Domain\Ads;

use App\Domain\AdPlatform\Contracts\AdPlatformAdapterInterface;
use App\Domain\AdPlatform\Exceptions\PlatformRateLimitException;
use App\Domain\AdPlatform\Exceptions\PlatformSyncException;
use App\Domain\Audit\AuditLogger;
use App\Models\AdCreative;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CreativeReviewService
{
    /**
     * @var list<string>
     */
    private const DEFAULT_PROHIBITED_CLAIMS = [
        '#1',
        'best seller',
        'bestseller',
        'guaranteed',
        'miracle',
        '100% free',
        'cure',
    ];

    public function __construct(
        private readonly AdPlatformAdapterInterface $adapter,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>|AdCreative  $input
     * @return array{
     *     spec_valid: bool,
     *     checks: list<array<string, mixed>>,
     *     normalized_media_meta: array<string, mixed>,
     * }
     */
    public function evaluateSpecs(array|AdCreative $input): array
    {
        $data = $input instanceof AdCreative ? $input->toArray() : $input;

        $creativeType = strtolower(trim((string) ($data['creative_type'] ?? 'sb_banner')));
        $name = trim((string) ($data['name'] ?? ''));
        $headline = trim((string) ($data['headline'] ?? ''));
        $brandName = trim((string) ($data['brand_name'] ?? ''));
        $logoUrl = $this->nullableTrimmedString($data['logo_url'] ?? null);
        $mediaUrl = $this->nullableTrimmedString($data['media_url'] ?? null);
        $clickUrl = $this->nullableTrimmedString($data['click_url'] ?? null);

        $rawMeta = is_array($data['media_meta'] ?? null) ? $data['media_meta'] : [];

        $width = $this->toPositiveIntOrNull($rawMeta['width'] ?? null);
        $height = $this->toPositiveIntOrNull($rawMeta['height'] ?? null);
        $durationSec = $this->toNumericOrNull($rawMeta['duration_sec'] ?? null);

        $fileSizeKb = $this->toNumericOrNull($rawMeta['file_size_kb'] ?? null);
        if ($fileSizeKb === null) {
            $fileSizeMb = $this->toNumericOrNull($rawMeta['file_size_mb'] ?? null);
            if ($fileSizeMb !== null && $fileSizeMb > 0) {
                $fileSizeKb = (int) round($fileSizeMb * 1024);
            }
        }

        $explicitFormat = strtolower(trim((string) ($rawMeta['format'] ?? '')));
        $mimeType = $this->nullableTrimmedString($rawMeta['mime_type'] ?? null);
        $inferredFormat = $this->resolveFormat($explicitFormat, $mimeType, $mediaUrl);
        $rawAspectRatio = $this->nullableTrimmedString($rawMeta['aspect_ratio'] ?? null);
        $computedAspectRatio = $this->computeAspectRatio($width, $height) ?? $rawAspectRatio;

        /** @var array<string, mixed> $creativeConfig */
        $creativeConfig = (array) config('ad_platform.creatives', []);
        /** @var list<string> $prohibitedClaims */
        $prohibitedClaims = array_values(array_filter(
            array_map(
                static fn (mixed $term): string => trim((string) $term),
                (array) ($creativeConfig['prohibited_claims'] ?? self::DEFAULT_PROHIBITED_CLAIMS),
            ),
            static fn (string $term): bool => $term !== '',
        ));

        $checks = match ($creativeType) {
            'sv_video' => $this->evaluateSvVideo(
                config: (array) ($creativeConfig['sv_video'] ?? []),
                prohibitedClaims: $prohibitedClaims,
                name: $name,
                headline: $headline,
                brandName: $brandName,
                logoUrl: $logoUrl,
                mediaUrl: $mediaUrl,
                clickUrl: $clickUrl,
                width: $width,
                height: $height,
                aspectRatio: $computedAspectRatio,
                durationSec: $durationSec,
                fileSizeKb: $fileSizeKb,
                format: $inferredFormat,
            ),
            'dss_display' => $this->evaluateDssDisplay(
                config: (array) ($creativeConfig['dss_display'] ?? []),
                prohibitedClaims: $prohibitedClaims,
                name: $name,
                headline: $headline,
                brandName: $brandName,
                logoUrl: $logoUrl,
                mediaUrl: $mediaUrl,
                clickUrl: $clickUrl,
                width: $width,
                height: $height,
                fileSizeKb: $fileSizeKb,
                format: $inferredFormat,
            ),
            default => $this->evaluateSbBanner(
                config: (array) ($creativeConfig['sb_banner'] ?? []),
                prohibitedClaims: $prohibitedClaims,
                name: $name,
                headline: $headline,
                brandName: $brandName,
                logoUrl: $logoUrl,
                mediaUrl: $mediaUrl,
                clickUrl: $clickUrl,
                width: $width,
                height: $height,
                fileSizeKb: $fileSizeKb,
                explicitFormat: $explicitFormat !== '' ? $explicitFormat : $this->mapMimeToFormat($mimeType),
            ),
        };

        $specValid = true;
        foreach ($checks as $check) {
            if (! ($check['passed'] ?? false)) {
                $specValid = false;

                break;
            }
        }

        $normalizedMeta = $rawMeta;
        $normalizedMeta['width'] = $width;
        $normalizedMeta['height'] = $height;
        $normalizedMeta['aspect_ratio'] = $computedAspectRatio;
        $normalizedMeta['duration_sec'] = $creativeType === 'sv_video' ? $durationSec : null;
        $normalizedMeta['file_size_kb'] = $fileSizeKb;
        $normalizedMeta['file_size_mb'] = $fileSizeKb !== null && $fileSizeKb > 0
            ? round($fileSizeKb / 1024, 2)
            : null;
        $normalizedMeta['format'] = $inferredFormat !== '' ? $inferredFormat : ($explicitFormat !== '' ? $explicitFormat : null);
        if ($mimeType !== null) {
            $normalizedMeta['mime_type'] = $mimeType;
        }
        $normalizedMeta['spec_passed'] = $specValid;
        $normalizedMeta['checks'] = $checks;

        return [
            'spec_valid' => $specValid,
            'checks' => $checks,
            'normalized_media_meta' => $normalizedMeta,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function submit(
        AdCreative $creative,
        User $actor,
        string $idempotencyKey,
        array $options = [],
    ): AdCreative {
        if ($creative->review_status !== 'draft') {
            $message = match ($creative->review_status) {
                'rejected' => 'Rejected creative must be updated before resubmitting for review.',
                'pending_review' => 'Creative is already pending review.',
                'approved' => 'Approved creative cannot be resubmitted.',
                default => 'Creative can only be submitted from draft status.',
            };

            throw new ConflictHttpException($message);
        }

        $specEval = $this->evaluateSpecs($creative);

        if (! $specEval['spec_valid']) {
            $errors = [];
            $failingMessages = [];

            foreach ($specEval['checks'] as $check) {
                if (! ($check['passed'] ?? false)) {
                    $key = (string) ($check['key'] ?? 'specs');
                    $msg = (string) ($check['message'] ?? 'Creative specification check failed.');
                    $errors[$key][] = $msg;
                    $failingMessages[] = $msg;
                }
            }

            if ($failingMessages !== []) {
                $errors['specs'] = $failingMessages;
            }

            throw ValidationException::withMessages($errors);
        }

        $before = $creative->toArray();

        $payload = [
            'id' => (int) $creative->id,
            'entity_type' => 'creative',
            'campaign_id' => $creative->campaign_id !== null ? (int) $creative->campaign_id : null,
            'creative_type' => $creative->creative_type,
            'name' => $creative->name,
            'headline' => $creative->headline,
            'brand_name' => $creative->brand_name,
            'logo_url' => $creative->logo_url,
            'media_url' => $creative->media_url,
            'click_url' => $creative->click_url,
            'review_status' => 'pending_review',
        ];

        try {
            $syncResult = $this->adapter->syncEntity(
                entityType: 'creative',
                adAccountId: (int) $creative->ad_account_id,
                payload: $payload,
                idempotencyKey: $idempotencyKey,
                options: $options,
            );
        } catch (PlatformRateLimitException|PlatformSyncException $e) {
            $this->auditLogger->log(
                module: 'ads',
                action: 'submit_creative',
                auditableType: AdCreative::class,
                auditableId: (int) $creative->id,
                before: $before,
                after: $before,
                actorType: 'human',
                executionStatus: 'failed',
                errorMessage: $e->getMessage(),
                tenantId: (int) $creative->tenant_id,
                actor: $actor,
            );

            throw $e;
        }

        $creative->forceFill([
            'review_status' => 'pending_review',
            'submitted_at' => Carbon::now('UTC'),
            'reviewed_at' => null,
            'rejection_reason' => null,
            'media_meta' => $specEval['normalized_media_meta'],
        ])->save();

        /** @var AdCreative $fresh */
        $fresh = $creative->fresh(['adAccount', 'campaign']) ?? $creative;

        $this->auditLogger->log(
            module: 'ads',
            action: 'submit_creative',
            auditableType: AdCreative::class,
            auditableId: (int) $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'human',
            executionStatus: 'success',
            apiLatencyMs: $syncResult->latencyMs,
            tenantId: (int) $fresh->tenant_id,
            actor: $actor,
        );

        return $fresh;
    }

    public function mockReview(
        AdCreative $creative,
        User $actor,
        string $decision,
        ?string $rejectionReason = null,
    ): AdCreative {
        if ($creative->review_status !== 'pending_review') {
            throw new ConflictHttpException(
                sprintf('Creative must be in pending_review status to review (current: %s).', $creative->review_status),
            );
        }

        $normalizedDecision = strtolower(trim($decision));
        if (! in_array($normalizedDecision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'decision' => ['Review decision must be approved or rejected.'],
            ]);
        }

        $trimmedReason = $rejectionReason !== null ? trim($rejectionReason) : '';
        if ($normalizedDecision === 'rejected' && $trimmedReason === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => ['Rejection reason is required when rejecting a creative.'],
            ]);
        }

        $before = $creative->toArray();

        $creative->forceFill([
            'review_status' => $normalizedDecision,
            'rejection_reason' => $normalizedDecision === 'rejected' ? $trimmedReason : null,
            'reviewed_at' => Carbon::now('UTC'),
        ])->save();

        /** @var AdCreative $fresh */
        $fresh = $creative->fresh(['adAccount', 'campaign']) ?? $creative;

        $this->auditLogger->log(
            module: 'ads',
            action: "mock_review_creative_{$normalizedDecision}",
            auditableType: AdCreative::class,
            auditableId: (int) $fresh->id,
            before: $before,
            after: $fresh->toArray(),
            actorType: 'external_sync',
            executionStatus: 'success',
            tenantId: (int) $fresh->tenant_id,
            actor: $actor,
        );

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $prohibitedClaims
     * @return list<array<string, mixed>>
     */
    private function evaluateSbBanner(
        array $config,
        array $prohibitedClaims,
        string $name,
        string $headline,
        string $brandName,
        ?string $logoUrl,
        ?string $mediaUrl,
        ?string $clickUrl,
        ?int $width,
        ?int $height,
        int|float|null $fileSizeKb,
        string $explicitFormat,
    ): array {
        $minWidth = max(1, (int) ($config['min_width'] ?? 1200));
        $minHeight = max(1, (int) ($config['min_height'] ?? 628));
        $maxHeadlineLen = max(5, (int) ($config['max_headline_length'] ?? 45));
        $maxBrandLen = max(2, (int) ($config['max_brand_name_length'] ?? 35));
        $maxFileSizeKb = max(1, (int) ($config['max_file_size_kb'] ?? 5120));
        /** @var list<string> $allowedFormats */
        $allowedFormats = array_values(array_map(
            static fn (mixed $fmt): string => strtolower(trim((string) $fmt)),
            (array) ($config['allowed_formats'] ?? ['jpg', 'jpeg', 'png']),
        ));
        $requireLogoUrl = (bool) ($config['require_logo_url'] ?? true);

        $checks = [];

        // 1. brand_name
        $brandLen = mb_strlen($brandName, 'UTF-8');
        $brandPassed = $brandLen >= 2 && $brandLen <= $maxBrandLen;
        $checks[] = $this->makeCheck(
            key: 'brand_name',
            label: 'Brand Name',
            passed: $brandPassed,
            expected: "2..{$maxBrandLen} chars",
            actual: "{$brandLen} chars",
            messageEn: $brandPassed
                ? "Brand name length ({$brandLen}/{$maxBrandLen}) complies with SB guidelines."
                : "Brand name is required and must be between 2 and {$maxBrandLen} characters.",
            messageZh: $brandPassed
                ? "品牌名称长度符合规范（{$brandLen}/{$maxBrandLen} 字符）。"
                : "品牌名称必填且长度需在 2 至 {$maxBrandLen} 个字符之间。",
        );

        // 2. headline_length
        $headlineLen = mb_strlen($headline, 'UTF-8');
        $headlinePassed = $headlineLen >= 5 && $headlineLen <= $maxHeadlineLen;
        $checks[] = $this->makeCheck(
            key: 'headline_length',
            label: 'Headline Length',
            passed: $headlinePassed,
            expected: "5..{$maxHeadlineLen} chars",
            actual: "{$headlineLen} chars",
            messageEn: $headlinePassed
                ? "Headline length ({$headlineLen}/{$maxHeadlineLen}) complies with SB banner rules."
                : "SB banner headline is required and must be between 5 and {$maxHeadlineLen} characters.",
            messageZh: $headlinePassed
                ? "广告主标题长度符合 SB 横幅规范（{$headlineLen}/{$maxHeadlineLen} 字符）。"
                : "SB 横幅主标题必填且长度需在 5 至 {$maxHeadlineLen} 个字符之间。",
        );

        // 3. prohibited_claims
        $checks[] = $this->evaluateProhibitedClaimsCheck($prohibitedClaims, $headline, $brandName, $name);

        // 4. https_urls
        $logoOk = ! $requireLogoUrl || $this->isValidHttpsUrl($logoUrl);
        $effectiveMediaUrl = $mediaUrl ?? ($requireLogoUrl ? $logoUrl : null);
        $mediaOk = $this->isValidHttpsUrl($effectiveMediaUrl);
        $clickOk = $this->isValidHttpsUrl($clickUrl);
        $urlsPassed = $logoOk && $mediaOk && $clickOk;

        $badUrlFields = [];
        if (! $logoOk) {
            $badUrlFields[] = 'logo_url';
        }
        if (! $mediaOk) {
            $badUrlFields[] = 'media_url';
        }
        if (! $clickOk) {
            $badUrlFields[] = 'click_url';
        }

        $checks[] = $this->makeCheck(
            key: 'https_urls',
            label: 'HTTPS URLs',
            passed: $urlsPassed,
            expected: 'Logo + Media + Click HTTPS',
            actual: $urlsPassed ? 'HTTPS OK' : implode(', ', $badUrlFields),
            messageEn: $urlsPassed
                ? 'Logo, media, and click URLs all use valid https:// addresses.'
                : 'Valid https:// URL required for: '.implode(', ', $badUrlFields).'.',
            messageZh: $urlsPassed
                ? '品牌 Logo、媒体素材与落地页链接均为有效的 https:// 地址。'
                : '以下链接缺失或未使用有效的 https:// 协议：'.implode('、', $badUrlFields).'。',
        );

        // 5. resolution (+ optional format check if provided)
        $dimensionsOk = $width !== null && $height !== null && $width >= $minWidth && $height >= $minHeight;
        $formatOk = $explicitFormat === '' || in_array($explicitFormat, $allowedFormats, true);
        $resolutionPassed = $dimensionsOk && $formatOk;
        $actualRes = $width !== null && $height !== null ? "{$width} × {$height} px" : '--';
        if ($explicitFormat !== '') {
            $actualRes .= ' ('.strtoupper($explicitFormat).')';
        }
        $expectedRes = ">= {$minWidth} × {$minHeight} px (".strtoupper(implode('/', $allowedFormats)).')';

        $resFailureEn = match (true) {
            ! $dimensionsOk && ! $formatOk => "SB banner requires >= {$minWidth}x{$minHeight} px and format in ".strtoupper(implode('/', $allowedFormats)).'.',
            ! $dimensionsOk => "SB banner resolution must be at least {$minWidth}x{$minHeight} px.",
            default => 'SB banner image format must be '.strtoupper(implode('/', $allowedFormats)).'.',
        };
        $resFailureZh = match (true) {
            ! $dimensionsOk && ! $formatOk => "SB 横幅分辨率需至少 {$minWidth}×{$minHeight} px 且格式为 ".strtoupper(implode('/', $allowedFormats)).'。',
            ! $dimensionsOk => "SB 横幅分辨率需至少 {$minWidth}×{$minHeight} px。",
            default => 'SB 横幅文件格式必须为 '.strtoupper(implode('/', $allowedFormats)).'。',
        };

        $checks[] = $this->makeCheck(
            key: 'resolution',
            label: 'Resolution',
            passed: $resolutionPassed,
            expected: $expectedRes,
            actual: $actualRes,
            messageEn: $resolutionPassed
                ? "Image resolution ({$width}x{$height}) meets SB banner minimum."
                : $resFailureEn,
            messageZh: $resolutionPassed
                ? "图片分辨率满足 SB 横幅最低要求（{$width}×{$height}）。"
                : $resFailureZh,
        );

        // 6. file_size
        $sizePassed = $fileSizeKb !== null && $fileSizeKb > 0 && $fileSizeKb <= $maxFileSizeKb;
        $checks[] = $this->makeCheck(
            key: 'file_size',
            label: 'File Size',
            passed: $sizePassed,
            expected: "<= {$maxFileSizeKb} KB",
            actual: $fileSizeKb !== null ? "{$fileSizeKb} KB" : '--',
            messageEn: $sizePassed
                ? "File size ({$fileSizeKb} KB) is within the {$maxFileSizeKb} KB limit."
                : "File size must be > 0 and <= {$maxFileSizeKb} KB.",
            messageZh: $sizePassed
                ? "文件体积符合规范（{$fileSizeKb} KB <= {$maxFileSizeKb} KB）。"
                : "文件大小必须大于 0 且不超过 {$maxFileSizeKb} KB。",
        );

        return $checks;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $prohibitedClaims
     * @return list<array<string, mixed>>
     */
    private function evaluateSvVideo(
        array $config,
        array $prohibitedClaims,
        string $name,
        string $headline,
        string $brandName,
        ?string $logoUrl,
        ?string $mediaUrl,
        ?string $clickUrl,
        ?int $width,
        ?int $height,
        ?string $aspectRatio,
        int|float|null $durationSec,
        int|float|null $fileSizeKb,
        string $format,
    ): array {
        $minWidth = max(1, (int) ($config['min_width'] ?? 1280));
        $minHeight = max(1, (int) ($config['min_height'] ?? 720));
        $minDuration = max(1, (int) ($config['min_duration_sec'] ?? 6));
        $maxDuration = max($minDuration, (int) ($config['max_duration_sec'] ?? 45));
        $maxFileSizeKb = max(1, (int) ($config['max_file_size_kb'] ?? 512000));
        /** @var list<string> $allowedFormats */
        $allowedFormats = array_values(array_map(
            static fn (mixed $fmt): string => strtolower(trim((string) $fmt)),
            (array) ($config['allowed_formats'] ?? ['mp4', 'mov']),
        ));

        $checks = [];

        // 1. brand_name
        $brandLen = mb_strlen($brandName, 'UTF-8');
        $brandPassed = $brandLen >= 2 && $brandLen <= 35;
        $checks[] = $this->makeCheck(
            key: 'brand_name',
            label: 'Brand Name',
            passed: $brandPassed,
            expected: '2..35 chars',
            actual: "{$brandLen} chars",
            messageEn: $brandPassed
                ? "Brand name length ({$brandLen}/35) complies with SV guidelines."
                : 'Brand name is required and must be between 2 and 35 characters.',
            messageZh: $brandPassed
                ? "品牌名称长度符合规范（{$brandLen}/35 字符）。"
                : '品牌名称必填且长度需在 2 至 35 个字符之间。',
        );

        // 2. headline_length
        $headlineLen = mb_strlen($headline, 'UTF-8');
        $headlinePassed = $headlineLen >= 1 && $headlineLen <= 60;
        $checks[] = $this->makeCheck(
            key: 'headline_length',
            label: 'Headline Length',
            passed: $headlinePassed,
            expected: '1..60 chars',
            actual: "{$headlineLen} chars",
            messageEn: $headlinePassed
                ? "Video headline length ({$headlineLen}/60) complies with SV limits."
                : 'SV video headline is required and must not exceed 60 characters.',
            messageZh: $headlinePassed
                ? "视频广告标题长度合规（{$headlineLen}/60 字符）。"
                : 'SV 视频标题必填且长度不得超过 60 个字符。',
        );

        // 3. prohibited_claims
        $checks[] = $this->evaluateProhibitedClaimsCheck($prohibitedClaims, $headline, $brandName, $name);

        // 4. https_urls
        $mediaOk = $this->isValidHttpsUrl($mediaUrl);
        $clickOk = $this->isValidHttpsUrl($clickUrl);
        $logoOk = $logoUrl === null || $this->isValidHttpsUrl($logoUrl);
        $urlsPassed = $mediaOk && $clickOk && $logoOk;

        $badUrlFields = [];
        if (! $mediaOk) {
            $badUrlFields[] = 'media_url';
        }
        if (! $clickOk) {
            $badUrlFields[] = 'click_url';
        }
        if (! $logoOk) {
            $badUrlFields[] = 'logo_url';
        }

        $checks[] = $this->makeCheck(
            key: 'https_urls',
            label: 'HTTPS URLs',
            passed: $urlsPassed,
            expected: 'Media + Click HTTPS',
            actual: $urlsPassed ? 'HTTPS OK' : implode(', ', $badUrlFields),
            messageEn: $urlsPassed
                ? 'Video media and landing click URLs use valid https:// protocol.'
                : 'Valid https:// URL required for: '.implode(', ', $badUrlFields).'.',
            messageZh: $urlsPassed
                ? '视频媒体链接与落地页链接均为有效的 https:// 地址。'
                : '以下链接缺失或未使用有效的 https:// 协议：'.implode('、', $badUrlFields).'。',
        );

        // 5. resolution
        $resPassed = $width !== null && $height !== null && $width >= $minWidth && $height >= $minHeight;
        $checks[] = $this->makeCheck(
            key: 'resolution',
            label: 'Resolution',
            passed: $resPassed,
            expected: ">= {$minWidth} × {$minHeight} px",
            actual: $width !== null && $height !== null ? "{$width} × {$height} px" : '--',
            messageEn: $resPassed
                ? "Video resolution ({$width}x{$height}) meets 720p+ requirement."
                : "SV video resolution must be at least {$minWidth}x{$minHeight} px.",
            messageZh: $resPassed
                ? "视频分辨率达到 720p+ 规范（{$width}×{$height}）。"
                : "SV 视频分辨率需至少 {$minWidth}×{$minHeight} px。",
        );

        // 6. aspect_ratio
        if ($width !== null && $height !== null && $width > 0 && $height > 0) {
            $numericRatio = $width / $height;
            $ratioPassed = $numericRatio >= 1.70 && $numericRatio <= 1.85;
            $actualRatio = $aspectRatio ?? sprintf('%.2f:1', $numericRatio);
        } else {
            $ratioPassed = $aspectRatio === '16:9';
            $actualRatio = $aspectRatio ?? '--';
        }

        $checks[] = $this->makeCheck(
            key: 'aspect_ratio',
            label: 'Aspect Ratio',
            passed: $ratioPassed,
            expected: '16:9 (1.70..1.85)',
            actual: $actualRatio,
            messageEn: $ratioPassed
                ? 'Aspect ratio matches 16:9 widescreen specification.'
                : 'SV video must have a 16:9 aspect ratio (width/height between 1.70 and 1.85).',
            messageZh: $ratioPassed
                ? '画面宽高比符合 16:9 横版规范。'
                : 'SV 视频宽高比必须为 16:9（宽高比在 1.70~1.85 之间）。',
        );

        // 7. duration
        $durationPassed = $durationSec !== null && $durationSec >= $minDuration && $durationSec <= $maxDuration;
        $checks[] = $this->makeCheck(
            key: 'duration',
            label: 'Video Duration',
            passed: $durationPassed,
            expected: "{$minDuration}..{$maxDuration} s",
            actual: $durationSec !== null ? "{$durationSec} s" : '--',
            messageEn: $durationPassed
                ? "Video duration ({$durationSec}s) is within {$minDuration}-{$maxDuration}s."
                : "SV video duration must be between {$minDuration} and {$maxDuration} seconds.",
            messageZh: $durationPassed
                ? "视频时长符合 {$minDuration}~{$maxDuration} 秒规范（{$durationSec} 秒）。"
                : "SV 视频时长必须在 {$minDuration} 至 {$maxDuration} 秒之间。",
        );

        // 8. file_size & format
        $sizeOk = $fileSizeKb !== null && $fileSizeKb > 0 && $fileSizeKb <= $maxFileSizeKb;
        $formatOk = $format !== '' && in_array($format, $allowedFormats, true);
        $filePassed = $sizeOk && $formatOk;
        $allowedFmtLabel = strtoupper(implode('/', $allowedFormats));

        $fileFailureEn = match (true) {
            ! $sizeOk && ! $formatOk => "SV video must be {$allowedFmtLabel} and > 0 and <= {$maxFileSizeKb} KB.",
            ! $formatOk => "SV video format must be {$allowedFmtLabel}.",
            default => "SV video file size must be > 0 and <= {$maxFileSizeKb} KB.",
        };
        $fileFailureZh = match (true) {
            ! $sizeOk && ! $formatOk => "视频格式需为 {$allowedFmtLabel} 且大小在 1~{$maxFileSizeKb} KB 之间。",
            ! $formatOk => "SV 视频格式必须为 {$allowedFmtLabel}。",
            default => "SV 视频文件大小必须大于 0 且不超过 {$maxFileSizeKb} KB。",
        };

        $checks[] = $this->makeCheck(
            key: 'file_size',
            label: 'File Size & Format',
            passed: $filePassed,
            expected: "<= {$maxFileSizeKb} KB ({$allowedFmtLabel})",
            actual: ($fileSizeKb !== null ? "{$fileSizeKb} KB" : '--').' ('.($format !== '' ? strtoupper($format) : '--').')',
            messageEn: $filePassed
                ? "Video file size ({$fileSizeKb} KB) and format (".strtoupper($format).') comply.'
                : $fileFailureEn,
            messageZh: $filePassed
                ? '视频文件体积与格式符合规范（'.strtoupper($format)." · {$fileSizeKb} KB）。"
                : $fileFailureZh,
        );

        return $checks;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $prohibitedClaims
     * @return list<array<string, mixed>>
     */
    private function evaluateDssDisplay(
        array $config,
        array $prohibitedClaims,
        string $name,
        string $headline,
        string $brandName,
        ?string $logoUrl,
        ?string $mediaUrl,
        ?string $clickUrl,
        ?int $width,
        ?int $height,
        int|float|null $fileSizeKb,
        string $format,
    ): array {
        /** @var list<string> $allowedSizes */
        $allowedSizes = array_values(array_filter(
            array_map(
                static fn (mixed $size): string => strtolower(trim((string) $size)),
                (array) ($config['allowed_sizes'] ?? ['300x250', '728x90', '970x250', '320x50', '160x600', '300x600', '1200x628']),
            ),
            static fn (string $size): bool => $size !== '',
        ));
        $maxFileSizeKb = max(1, (int) ($config['max_file_size_kb'] ?? 5120));
        /** @var list<string> $allowedFormats */
        $allowedFormats = array_values(array_filter(
            array_map(
                static fn (mixed $fmt): string => strtolower(trim((string) $fmt)),
                (array) ($config['allowed_formats'] ?? ['jpg', 'jpeg', 'png', 'gif', 'webp']),
            ),
            static fn (string $fmt): bool => $fmt !== '',
        ));
        $requireHttps = (bool) ($config['require_https_urls'] ?? true);

        $namePassed = $name !== '';
        $mediaOk = ! $requireHttps || $this->isValidHttpsUrl($mediaUrl);
        $clickOk = ! $requireHttps || $this->isValidHttpsUrl($clickUrl);
        $logoOk = ! $requireHttps || $logoUrl === null || $this->isValidHttpsUrl($logoUrl);
        $urlsPassed = $mediaOk && $clickOk && $logoOk;

        $badUrlFields = [];
        if (! $mediaOk) {
            $badUrlFields[] = 'media_url';
        }
        if (! $clickOk) {
            $badUrlFields[] = 'click_url';
        }
        if (! $logoOk) {
            $badUrlFields[] = 'logo_url';
        }

        $dimensionsPositive = $width !== null && $height !== null && $width > 0 && $height > 0;
        $sizeKey = $dimensionsPositive ? "{$width}x{$height}" : '';
        $sizeAllowed = $dimensionsPositive && in_array($sizeKey, $allowedSizes, true);
        $resPassed = $dimensionsPositive && $sizeAllowed;
        $allowedSizesLabel = implode(', ', $allowedSizes);

        $resFailureEn = ! $dimensionsPositive
            ? 'Positive width and height dimensions are required.'
            : sprintf('Display creative dimensions (%s) must be one of: %s.', $sizeKey, $allowedSizesLabel);
        $resFailureZh = ! $dimensionsPositive
            ? '需要提供有效的正数宽高尺寸。'
            : sprintf('展示创意尺寸（%s）不在允许规格范围内（%s）。', $sizeKey, $allowedSizesLabel);

        $sizeOk = $fileSizeKb !== null && $fileSizeKb > 0 && $fileSizeKb <= $maxFileSizeKb;
        $normalizedFormat = strtolower(trim($format));
        $formatOk = $normalizedFormat === '' || in_array($normalizedFormat, $allowedFormats, true);
        $allowedFormatsLabel = strtoupper(implode('/', $allowedFormats));

        return [
            $this->makeCheck(
                key: 'name',
                label: 'Creative Name',
                passed: $namePassed,
                expected: 'Non-empty name',
                actual: $name !== '' ? $name : '--',
                messageEn: $namePassed ? 'Creative name is present.' : 'Creative name is required.',
                messageZh: $namePassed ? '创意名称已填写。' : '创意名称不能为空。',
            ),
            $this->evaluateProhibitedClaimsCheck($prohibitedClaims, $headline, $brandName, $name),
            $this->makeCheck(
                key: 'https_urls',
                label: 'HTTPS URLs',
                passed: $urlsPassed,
                expected: 'Media + Click HTTPS',
                actual: $urlsPassed ? 'HTTPS OK' : implode(', ', $badUrlFields),
                messageEn: $urlsPassed
                    ? 'Display creative media and click URLs use valid https:// addresses.'
                    : 'Valid https:// URL required for: '.implode(', ', $badUrlFields).'.',
                messageZh: $urlsPassed
                    ? '展示创意媒体与落地页链接均为有效的 https:// 地址。'
                    : '以下链接缺失或未使用有效的 https:// 协议：'.implode('、', $badUrlFields).'。',
            ),
            $this->makeCheck(
                key: 'resolution',
                label: 'Dimensions',
                passed: $resPassed,
                expected: $allowedSizesLabel,
                actual: $width !== null && $height !== null ? "{$width} × {$height} px" : '--',
                messageEn: $resPassed
                    ? "Display creative dimensions ({$width}x{$height}) match allowed DSS sizes."
                    : $resFailureEn,
                messageZh: $resPassed
                    ? "展示创意尺寸符合 DSS 规范（{$width}×{$height}）。"
                    : $resFailureZh,
            ),
            $this->makeCheck(
                key: 'file_size',
                label: 'File Size',
                passed: $sizeOk,
                expected: "<= {$maxFileSizeKb} KB",
                actual: $fileSizeKb !== null ? "{$fileSizeKb} KB" : '--',
                messageEn: $sizeOk
                    ? "File size ({$fileSizeKb} KB) is within the {$maxFileSizeKb} KB limit."
                    : "File size must be > 0 and <= {$maxFileSizeKb} KB.",
                messageZh: $sizeOk
                    ? "文件体积符合规范（{$fileSizeKb} KB <= {$maxFileSizeKb} KB）。"
                    : "文件大小必须大于 0 且不超过 {$maxFileSizeKb} KB。",
            ),
            $this->makeCheck(
                key: 'format',
                label: 'Format',
                passed: $formatOk,
                expected: $allowedFormatsLabel,
                actual: $normalizedFormat !== '' ? strtoupper($normalizedFormat) : '--',
                messageEn: $formatOk
                    ? ($normalizedFormat !== '' ? sprintf('Image format (%s) complies with DSS display specs.', strtoupper($normalizedFormat)) : 'No conflicting format specified.')
                    : "DSS display format must be {$allowedFormatsLabel}.",
                messageZh: $formatOk
                    ? ($normalizedFormat !== '' ? sprintf('图片格式符合 DSS 展示规范（%s）。', strtoupper($normalizedFormat)) : '未指定冲突格式。')
                    : "DSS 展示创意格式必须为 {$allowedFormatsLabel}。",
            ),
        ];
    }

    /**
     * @param  list<string>  $prohibitedClaims
     * @return array<string, mixed>
     */
    private function evaluateProhibitedClaimsCheck(
        array $prohibitedClaims,
        string $headline,
        string $brandName,
        string $name,
    ): array {
        $matchedTerm = $this->findMatchedProhibitedClaim([$headline, $brandName, $name], $prohibitedClaims);
        $isAllCapsShouting = $this->isAllUppercaseShouting($headline);
        $passed = $matchedTerm === null && ! $isAllCapsShouting;

        if ($matchedTerm !== null) {
            return $this->makeCheck(
                key: 'prohibited_claims',
                label: 'Prohibited Claims',
                passed: false,
                expected: 'No prohibited claims or shouting',
                actual: $matchedTerm,
                messageEn: sprintf('Prohibited marketing claim detected ("%s").', $matchedTerm),
                messageZh: sprintf('检测到广告违禁词或绝对化声明（"%s"），请修改后再提审。', $matchedTerm),
            );
        }

        if ($isAllCapsShouting) {
            return $this->makeCheck(
                key: 'prohibited_claims',
                label: 'Prohibited Claims',
                passed: false,
                expected: 'No prohibited claims or shouting',
                actual: 'ALL CAPS',
                messageEn: 'Headline must not use all-uppercase shouting.',
                messageZh: '广告主标题不得全部使用大写字母（禁止全大写夸大表述）。',
            );
        }

        return $this->makeCheck(
            key: 'prohibited_claims',
            label: 'Prohibited Claims',
            passed: true,
            expected: 'No prohibited claims or shouting',
            actual: 'Clean',
            messageEn: 'No prohibited marketing claims or all-caps shouting detected.',
            messageZh: '未检测到广告违禁词、绝对化声明或全大写表述。',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function makeCheck(
        string $key,
        string $label,
        bool $passed,
        string $expected,
        string|int|float $actual,
        string $messageEn,
        string $messageZh,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'passed' => $passed,
            'status' => $passed ? 'pass' : 'fail',
            'expected' => $expected,
            'actual' => $actual,
            'message' => $messageEn,
            'message_zh' => $messageZh,
            'message_en' => $messageEn,
        ];
    }

    /**
     * @param  list<string>  $texts
     * @param  list<string>  $prohibitedClaims
     */
    private function findMatchedProhibitedClaim(array $texts, array $prohibitedClaims): ?string
    {
        foreach ($texts as $text) {
            $trimmed = trim($text);
            if ($trimmed === '') {
                continue;
            }

            foreach ($prohibitedClaims as $term) {
                $quoted = preg_quote($term, '/');
                $pattern = '/(?<![\p{L}\p{N}])'.$quoted.'(?![\p{L}\p{N}])/iu';
                if (preg_match($pattern, $trimmed) === 1) {
                    return $term;
                }
            }
        }

        return null;
    }

    private function isAllUppercaseShouting(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        $uppercaseCount = preg_match_all('/\p{Lu}/u', $trimmed);
        $lowercaseCount = preg_match_all('/\p{Ll}/u', $trimmed);

        return is_int($uppercaseCount) && $uppercaseCount >= 4 && $lowercaseCount === 0;
    }

    private function isValidHttpsUrl(?string $url): bool
    {
        if ($url === null) {
            return false;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/\s/', $trimmed) === 1) {
            return false;
        }

        if (! str_starts_with(strtolower($trimmed), 'https://')) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && is_string($parts['host'] ?? null)
            && trim((string) $parts['host']) !== '';
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function toPositiveIntOrNull(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $intVal = (int) round((float) $value);

        return $intVal > 0 ? $intVal : null;
    }

    private function toNumericOrNull(mixed $value): int|float|null
    {
        if (! is_numeric($value)) {
            return null;
        }

        $floatVal = (float) $value;
        if ((float) ((int) $floatVal) === $floatVal) {
            return (int) $floatVal;
        }

        return round($floatVal, 2);
    }

    private function resolveFormat(string $explicitFormat, ?string $mimeType, ?string $mediaUrl): string
    {
        if ($explicitFormat !== '') {
            return $explicitFormat;
        }

        $fromMime = $this->mapMimeToFormat($mimeType);
        if ($fromMime !== '') {
            return $fromMime;
        }

        if ($mediaUrl !== null) {
            $path = parse_url($mediaUrl, PHP_URL_PATH);
            if (is_string($path) && $path !== '') {
                $ext = strtolower(trim((string) pathinfo($path, PATHINFO_EXTENSION)));
                if ($ext !== '') {
                    return $ext;
                }
            }
        }

        return '';
    }

    private function mapMimeToFormat(?string $mimeType): string
    {
        if ($mimeType === null) {
            return '';
        }

        return match (strtolower(trim($mimeType))) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            default => '',
        };
    }

    private function computeAspectRatio(?int $width, ?int $height): ?string
    {
        if ($width === null || $height === null || $width <= 0 || $height <= 0) {
            return null;
        }

        $ratio = $width / $height;
        if ($ratio >= 1.70 && $ratio <= 1.85) {
            return '16:9';
        }

        $divisor = $this->gcd($width, $height);

        return sprintf('%d:%d', intdiv($width, $divisor), intdiv($height, $divisor));
    }

    private function gcd(int $a, int $b): int
    {
        $x = abs($a);
        $y = abs($b);

        while ($y !== 0) {
            $tmp = $y;
            $y = $x % $y;
            $x = $tmp;
        }

        return $x > 0 ? $x : 1;
    }
}
