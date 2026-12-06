<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import {
  CheckCircleFilled,
  CloseCircleFilled,
  EditOutlined,
  ExclamationCircleFilled,
} from '@ant-design/icons-vue';
import { mockReviewCreative } from '@/api/creatives';
import { extractApiError } from '@/api/http';
import { useAppStore } from '@/stores/app';
import { useAuthStore } from '@/stores/auth';
import type { AdCreativeItem, CreativeSpecCheckItem } from '@/types/phase4';
import { formatDateTime } from '@/utils/dayjs';
import { formatNumber } from '@/utils/decimal';

const props = withDefaults(
  defineProps<{
    open: boolean;
    creative?: AdCreativeItem | null;
  }>(),
  {
    creative: null,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  reviewed: [creative: AdCreativeItem];
  'request-edit': [creative: AdCreativeItem];
}>();

const { t, te } = useI18n();
const appStore = useAppStore();
const authStore = useAuthStore();

const decision = ref<'approved' | 'rejected'>('approved');
const rejectionReason = ref('');
const reasonError = ref('');
const submitting = ref(false);

const canManage = computed(() => authStore.hasPermission('ads.creatives.manage'));
const canMockReview = computed(
  () => Boolean(props.creative && props.creative.review_status === 'pending_review' && canManage.value),
);

watch(
  [() => props.open, () => props.creative],
  ([isOpen]) => {
    if (!isOpen) {
      return;
    }
    decision.value = 'approved';
    rejectionReason.value = '';
    reasonError.value = '';
  },
  { immediate: true },
);

watch(decision, (val) => {
  if (val === 'approved') {
    reasonError.value = '';
  }
});

const specChecks = computed<CreativeSpecCheckItem[]>(() => {
  if (!props.creative) {
    return [];
  }
  if (Array.isArray(props.creative.spec_checks) && props.creative.spec_checks.length > 0) {
    return props.creative.spec_checks;
  }
  if (Array.isArray(props.creative.media_meta?.checks)) {
    return props.creative.media_meta.checks;
  }
  return [];
});

const isSpecValid = computed<boolean>(() => {
  if (!props.creative) {
    return false;
  }
  if (typeof props.creative.spec_valid === 'boolean') {
    return props.creative.spec_valid;
  }
  if (typeof props.creative.media_meta?.spec_passed === 'boolean') {
    return props.creative.media_meta.spec_passed;
  }
  return specChecks.value.length > 0 ? specChecks.value.every((c) => c.passed) : true;
});

function creativeTypeColor(type: string): string {
  switch (type) {
    case 'sb_banner':
      return 'purple';
    case 'sv_video':
      return 'cyan';
    case 'dss_display':
      return 'geekblue';
    default:
      return 'default';
  }
}

function reviewStatusColor(status: string): string {
  switch (status) {
    case 'approved':
      return 'success';
    case 'pending_review':
      return 'processing';
    case 'rejected':
      return 'error';
    default:
      return 'default';
  }
}

function resolveTypeLabel(type: string): string {
  const key = `creatives.types.${type}`;
  return te(key) ? t(key) : type;
}

function resolveStatusLabel(status: string): string {
  const key = `creatives.statuses.${status}`;
  return te(key) ? t(key) : status;
}

function resolveCheckLabel(check: CreativeSpecCheckItem): string {
  if (check.label && check.label.trim() !== '') {
    return check.label;
  }
  const key = `creatives.specs.checks.${check.key}`;
  return te(key) ? t(key) : check.key;
}

function resolveCheckMessage(check: CreativeSpecCheckItem): string {
  if (appStore.locale === 'zh-CN') {
    return check.message_zh || check.message || check.message_en || '';
  }
  return check.message_en || check.message || check.message_zh || '';
}

function isHttpsUrl(url: string | null | undefined): boolean {
  if (!url) {
    return false;
  }
  return /^https:\/\//i.test(url.trim());
}

const resolutionText = computed<string>(() => {
  const meta = props.creative?.media_meta;
  if (!meta) return '--';
  const w = meta.width;
  const h = meta.height;
  if (w && h) {
    return `${w} × ${h} px`;
  }
  return '--';
});

const fileSizeText = computed<string>(() => {
  const meta = props.creative?.media_meta;
  if (!meta || meta.file_size_kb === null || meta.file_size_kb === undefined) {
    return '--';
  }
  const kb = Number(meta.file_size_kb);
  if (!Number.isFinite(kb)) {
    return '--';
  }
  if (kb >= 1024) {
    return `${formatNumber(kb)} KB (${(kb / 1024).toFixed(2)} MB)`;
  }
  return `${formatNumber(kb)} KB`;
});

async function handleSubmitReview(): Promise<void> {
  if (!props.creative || !canMockReview.value || submitting.value) {
    return;
  }
  const trimmedReason = rejectionReason.value.trim();
  if (decision.value === 'rejected' && trimmedReason === '') {
    reasonError.value = t('creatives.reviewDrawer.rejectionReasonRequired');
    return;
  }
  reasonError.value = '';
  submitting.value = true;
  try {
    const updated = await mockReviewCreative(props.creative.id, {
      decision: decision.value,
      rejection_reason: decision.value === 'rejected' ? trimmedReason : null,
    });
    message.success(
      decision.value === 'approved'
        ? t('creatives.reviewDrawer.approveSuccess')
        : t('creatives.reviewDrawer.rejectSuccess'),
    );
    emit('reviewed', updated);
    emit('update:open', false);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    submitting.value = false;
  }
}

function handleRequestEdit(): void {
  if (!props.creative) {
    return;
  }
  emit('update:open', false);
  emit('request-edit', props.creative);
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="t('creatives.reviewDrawer.title')"
    :width="640"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <div v-if="creative" class="review-drawer-body">
      <p class="drawer-subtitle">{{ t('creatives.reviewDrawer.subtitle') }}</p>

      <a-alert
        v-if="creative.review_status === 'rejected' && creative.rejection_reason"
        type="error"
        show-icon
        :message="t('creatives.fields.rejectionReason')"
        :description="creative.rejection_reason"
      />

      <div class="detail-card">
        <div class="detail-header">
          <div class="detail-title-group">
            <h3 class="creative-name">{{ creative.name }}</h3>
            <div class="tag-row">
              <a-tag :color="creativeTypeColor(creative.creative_type)" class="mini-tag">
                {{ resolveTypeLabel(creative.creative_type) }}
              </a-tag>
              <a-tag :color="reviewStatusColor(creative.review_status)" class="mini-tag">
                {{ resolveStatusLabel(creative.review_status) }}
              </a-tag>
            </div>
          </div>
        </div>

        <div class="kv-grid">
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.adAccount') }}</span>
            <span class="kv-value">{{ creative.ad_account_name || `#${creative.ad_account_id}` }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.campaign') }}</span>
            <span class="kv-value">
              {{ creative.campaign_name || (creative.campaign_id ? `#${creative.campaign_id}` : '--') }}
            </span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.brandName') }}</span>
            <span class="kv-value">{{ creative.brand_name || '--' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.headline') }}</span>
            <span class="kv-value">{{ creative.headline || '--' }}</span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.submittedAt') }}</span>
            <span class="kv-value tabular-nums">
              {{ formatDateTime(creative.submitted_at, appStore.timezone) }}
            </span>
          </div>
          <div class="kv-item">
            <span class="kv-label">{{ t('creatives.fields.reviewedAt') }}</span>
            <span class="kv-value tabular-nums">
              {{ formatDateTime(creative.reviewed_at, appStore.timezone) }}
            </span>
          </div>
        </div>
      </div>

      <div class="detail-card">
        <div class="card-section-title">{{ t('creatives.fields.mediaMeta') }}</div>

        <div class="meta-metrics-grid tabular-nums">
          <div class="meta-metric">
            <span class="kv-label">{{ t('creatives.mediaFields.resolution') }}</span>
            <span class="meta-val">{{ resolutionText }}</span>
          </div>
          <div class="meta-metric">
            <span class="kv-label">{{ t('creatives.mediaFields.aspectRatio') }}</span>
            <span class="meta-val">{{ creative.media_meta?.aspect_ratio || '--' }}</span>
          </div>
          <div v-if="creative.creative_type === 'sv_video' || creative.media_meta?.duration_sec" class="meta-metric">
            <span class="kv-label">{{ t('creatives.mediaFields.durationSec') }}</span>
            <span class="meta-val">
              {{ creative.media_meta?.duration_sec !== null && creative.media_meta?.duration_sec !== undefined ? `${creative.media_meta.duration_sec} s` : '--' }}
            </span>
          </div>
          <div class="meta-metric">
            <span class="kv-label">{{ t('creatives.mediaFields.fileSizeKb') }}</span>
            <span class="meta-val">{{ fileSizeText }}</span>
          </div>
          <div class="meta-metric">
            <span class="kv-label">{{ t('creatives.mediaFields.format') }}</span>
            <span class="meta-val mono-text">
              {{ creative.media_meta?.format ? String(creative.media_meta.format).toUpperCase() : '--' }}
            </span>
          </div>
        </div>

        <div class="url-list">
          <div class="url-row">
            <span class="url-label">{{ t('creatives.fields.logoUrl') }}</span>
            <div class="url-val-wrap">
              <a-tag
                v-if="creative.logo_url"
                :color="isHttpsUrl(creative.logo_url) ? 'success' : 'error'"
                class="mini-tag"
              >
                {{ isHttpsUrl(creative.logo_url) ? 'HTTPS' : 'HTTP' }}
              </a-tag>
              <span class="url-text mono-text">{{ creative.logo_url || '--' }}</span>
            </div>
          </div>

          <div class="url-row">
            <span class="url-label">{{ t('creatives.fields.mediaUrl') }}</span>
            <div class="url-val-wrap">
              <a-tag
                v-if="creative.media_url"
                :color="isHttpsUrl(creative.media_url) ? 'success' : 'error'"
                class="mini-tag"
              >
                {{ isHttpsUrl(creative.media_url) ? 'HTTPS' : 'HTTP' }}
              </a-tag>
              <span class="url-text mono-text">{{ creative.media_url || '--' }}</span>
            </div>
          </div>

          <div class="url-row">
            <span class="url-label">{{ t('creatives.fields.clickUrl') }}</span>
            <div class="url-val-wrap">
              <a-tag
                v-if="creative.click_url"
                :color="isHttpsUrl(creative.click_url) ? 'success' : 'error'"
                class="mini-tag"
              >
                {{ isHttpsUrl(creative.click_url) ? 'HTTPS' : 'HTTP' }}
              </a-tag>
              <span class="url-text mono-text">{{ creative.click_url || '--' }}</span>
            </div>
          </div>
        </div>
      </div>

      <div class="detail-card">
        <div class="spec-header">
          <span class="card-section-title">{{ t('creatives.specs.title') }}</span>
          <a-tag :color="isSpecValid ? 'success' : 'error'" class="mini-tag">
            {{ isSpecValid ? t('creatives.specs.passed') : t('creatives.specs.failed') }}
          </a-tag>
        </div>

        <div v-if="specChecks.length > 0" class="checks-list">
          <div v-for="chk in specChecks" :key="chk.key" class="check-row">
            <div class="check-left">
              <CheckCircleFilled v-if="chk.passed" class="icon-pass" />
              <ExclamationCircleFilled v-else-if="chk.status === 'warn'" class="icon-warn" />
              <CloseCircleFilled v-else class="icon-fail" />
              <div class="check-info">
                <span class="check-name">{{ resolveCheckLabel(chk) }}</span>
                <span v-if="resolveCheckMessage(chk)" class="check-msg">
                  {{ resolveCheckMessage(chk) }}
                </span>
              </div>
            </div>
            <div v-if="chk.actual || chk.expected" class="check-nums tabular-nums">
              <span v-if="chk.actual" class="num-actual">{{ chk.actual }}</span>
              <span v-if="chk.expected" class="num-expected">{{ chk.expected }}</span>
            </div>
          </div>
        </div>

        <div v-else class="empty-checks">
          {{ isSpecValid ? t('creatives.specs.allPassed') : t('creatives.specs.hasFailures') }}
        </div>
      </div>

      <div v-if="canMockReview" v-permission="'ads.creatives.manage'" class="review-action-card">
        <div class="card-section-title">{{ t('creatives.reviewDrawer.decision') }}</div>

        <a-radio-group v-model:value="decision" class="decision-radio-group">
          <a-radio-button value="approved">
            {{ t('creatives.reviewDrawer.approveOption') }}
          </a-radio-button>
          <a-radio-button value="rejected">
            {{ t('creatives.reviewDrawer.rejectOption') }}
          </a-radio-button>
        </a-radio-group>

        <div v-if="decision === 'rejected'" class="reason-block">
          <label class="reason-label">
            <span class="required-star">*</span>
            {{ t('creatives.reviewDrawer.rejectionReason') }}
          </label>
          <a-textarea
            v-model:value="rejectionReason"
            :rows="3"
            :status="reasonError ? 'error' : undefined"
            :placeholder="t('creatives.reviewDrawer.rejectionReasonPlaceholder')"
            @input="reasonError = ''"
          />
          <div v-if="reasonError" class="reason-error">{{ reasonError }}</div>
        </div>
      </div>
    </div>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.close') }}</a-button>

        <a-button
          v-if="creative && creative.review_status === 'rejected' && canManage"
          v-permission="'ads.creatives.manage'"
          type="primary"
          @click="handleRequestEdit"
        >
          <template #icon><EditOutlined /></template>
          {{ t('creatives.actions.editAndResubmit') }}
        </a-button>

        <a-button
          v-if="canMockReview"
          v-permission="'ads.creatives.manage'"
          type="primary"
          :danger="decision === 'rejected'"
          :loading="submitting"
          @click="handleSubmitReview"
        >
          {{ t('creatives.reviewDrawer.submitReview') }}
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.review-drawer-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.drawer-subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-secondary);
}

.detail-card {
  padding: 12px 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.detail-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.detail-title-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.creative-name {
  margin: 0;
  font-size: 15px;
  font-weight: 700;
  color: var(--text-primary);
}

.tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.mini-tag {
  margin: 0;
  font-size: 11px;
  line-height: 18px;
}

.card-section-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.kv-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 14px;
  padding-top: 8px;
  border-top: 1px solid var(--border-subtle);
}

.kv-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.kv-label {
  font-size: 11px;
  color: var(--text-muted);
}

.kv-value {
  font-size: 12px;
  font-weight: 500;
  color: var(--text-primary);
  word-break: break-word;
}

.meta-metrics-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
  gap: 8px;
}

.meta-metric {
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.meta-val {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.url-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding-top: 6px;
  border-top: 1px dashed var(--border-subtle);
}

.url-row {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.url-label {
  font-size: 11px;
  color: var(--text-muted);
}

.url-val-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.url-text {
  font-size: 11px;
  color: var(--text-secondary);
  word-break: break-all;
}

.spec-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.checks-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.check-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface);
}

.check-left {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  min-width: 0;
}

.icon-pass {
  color: var(--status-success);
  margin-top: 2px;
  font-size: 14px;
  flex-shrink: 0;
}

.icon-warn {
  color: var(--status-warning);
  margin-top: 2px;
  font-size: 14px;
  flex-shrink: 0;
}

.icon-fail {
  color: var(--status-danger);
  margin-top: 2px;
  font-size: 14px;
  flex-shrink: 0;
}

.check-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.check-name {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.check-msg {
  font-size: 12px;
  color: var(--text-secondary);
}

.check-nums {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  text-align: right;
  font-size: 11px;
  flex-shrink: 0;
}

.num-actual {
  font-weight: 600;
  color: var(--text-primary);
}

.num-expected {
  color: var(--text-muted);
}

.empty-checks {
  font-size: 12px;
  color: var(--text-secondary);
}

.review-action-card {
  padding: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--accent-primary);
  background-color: var(--accent-primary-soft);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.decision-radio-group {
  display: flex;
  flex-wrap: wrap;
}

.reason-block {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.reason-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.required-star {
  color: var(--status-danger);
  margin-right: 4px;
}

.reason-error {
  font-size: 12px;
  color: var(--status-danger);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 560px) {
  .kv-grid {
    grid-template-columns: 1fr;
  }
}
</style>
