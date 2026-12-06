<?php

declare(strict_types=1);

namespace App\Http\Resources\Ads;

use App\Domain\Ads\CreativeReviewService;
use App\Models\AdCreative;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AdCreative
 */
class AdCreativeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('adAccount') ? $this->adAccount : null;
        $campaign = $this->relationLoaded('campaign') ? $this->campaign : null;

        $mediaMeta = is_array($this->media_meta) ? $this->media_meta : null;

        if (
            is_array($mediaMeta)
            && array_key_exists('spec_passed', $mediaMeta)
            && is_array($mediaMeta['checks'] ?? null)
        ) {
            $specValid = (bool) $mediaMeta['spec_passed'];
            $specChecks = array_values($mediaMeta['checks']);
        } else {
            $evaluated = app(CreativeReviewService::class)->evaluateSpecs($this->resource);
            $specValid = $evaluated['spec_valid'];
            $specChecks = $evaluated['checks'];
            $mediaMeta = $evaluated['normalized_media_meta'];
        }

        return [
            'id' => (int) $this->id,
            'tenant_id' => (int) $this->tenant_id,
            'ad_account_id' => (int) $this->ad_account_id,
            'ad_account_name' => $account?->name,
            'campaign_id' => $this->campaign_id !== null ? (int) $this->campaign_id : null,
            'campaign_name' => $campaign?->name,
            'campaign_type' => $campaign?->campaign_type,
            'creative_type' => $this->creative_type,
            'name' => $this->name,
            'headline' => $this->headline,
            'brand_name' => $this->brand_name,
            'logo_url' => $this->logo_url,
            'media_url' => $this->media_url,
            'media_meta' => $mediaMeta === [] ? null : $mediaMeta,
            'spec_checks' => $specChecks,
            'spec_valid' => $specValid,
            'click_url' => $this->click_url,
            'review_status' => $this->review_status,
            'rejection_reason' => $this->rejection_reason,
            'submitted_at' => $this->submitted_at?->utc()->toIso8601ZuluString(),
            'reviewed_at' => $this->reviewed_at?->utc()->toIso8601ZuluString(),
            'created_at' => $this->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
