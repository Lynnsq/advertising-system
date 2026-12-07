<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { message } from 'ant-design-vue';
import type { FormInstance, Rule } from 'ant-design-vue/es/form';
import {
  CheckCircleFilled,
  CloseCircleFilled,
  ExclamationCircleFilled,
  ThunderboltOutlined,
} from '@ant-design/icons-vue';
import { createCreative, submitCreative, updateCreative } from '@/api/creatives';
import { extractApiError } from '@/api/http';
import { useAppStore } from '@/stores/app';
import type { AdAccountItem } from '@/types/phase1';
import type { AdCampaignItem } from '@/types/phase2';
import {
  CREATIVE_SPEC_DEFAULTS,
  type AdCreativeItem,
  type AdCreativePayload,
  type CreativeMediaMeta,
  type CreativeSpecCheckItem,
  type CreativeType,
} from '@/types/phase4';

const PROHIBITED_CLAIMS = [
  '#1',
  'best seller',
  'bestseller',
  'guaranteed',
  'miracle',
  '100% free',
  'cure',
] as const;

const props = withDefaults(
  defineProps<{
    open: boolean;
    creative?: AdCreativeItem | null;
    adAccounts: AdAccountItem[];
    campaigns: AdCampaignItem[];
    defaultAdAccountId?: number;
  }>(),
  {
    creative: null,
    defaultAdAccountId: undefined,
  },
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [creative: AdCreativeItem];
}>();

const { t, te } = useI18n();
const appStore = useAppStore();

const formRef = ref<FormInstance>();
const saving = ref(false);
const savingAndSubmitting = ref(false);
const sessionCreative = ref<AdCreativeItem | null>(null);

const activeCreative = computed(() => sessionCreative.value ?? props.creative);
const isEditMode = computed(() => activeCreative.value !== null);
const isRejectedCreative = computed(() => activeCreative.value?.review_status === 'rejected');

const formState = reactive<{
  ad_account_id: number | undefined;
  campaign_id: number | undefined;
  creative_type: CreativeType | string;
  name: string;
  brand_name: string;
  headline: string;
  logo_url: string;
  media_url: string;
  click_url: string;
  width: number | null;
  height: number | null;
  duration_sec: number | null;
  file_size_kb: number | null;
  format: string;
}>({
  ad_account_id: undefined,
  campaign_id: undefined,
  creative_type: 'sb_banner',
  name: '',
  brand_name: '',
  headline: '',
  logo_url: '',
  media_url: '',
  click_url: '',
  width: 1200,
  height: 628,
  duration_sec: null,
  file_size_kb: 480,
  format: 'png',
});

const accountOptions = computed(() => {
  const list = props.adAccounts.map((acc) => ({
    value: acc.id,
    label: `${acc.name} (${acc.external_id} · ${acc.marketplace} · ${acc.currency})`,
  }));
  const currentAccId = activeCreative.value?.ad_account_id;
  if (currentAccId && !list.some((item) => item.value === currentAccId)) {
    list.unshift({
      value: currentAccId,
      label: activeCreative.value?.ad_account_name || `#${currentAccId}`,
    });
  }
  return list;
});

const DSS_STANDARD_SIZE_PRESETS = [
  { label: '300×250', width: 300, height: 250 },
  { label: '728×90', width: 728, height: 90 },
  { label: '970×250', width: 970, height: 250 },
  { label: '320×50', width: 320, height: 50 },
  { label: '160×600', width: 160, height: 600 },
  { label: '1200×628', width: 1200, height: 628 },
] as const;

const DSS_ALLOWED_SIZES = [
  '300x250',
  '728x90',
  '970x250',
  '320x50',
  '160x600',
  '300x600',
  '1200x628',
] as const;

const DSS_ALLOWED_FORMATS = ['jpg', 'jpeg', 'png', 'gif', 'webp'] as const;
const DSS_MAX_FILE_SIZE_KB = 5120;

const creativeTypeOptions = computed(() => [
  { value: 'sb_banner', label: t('creatives.types.sb_banner') },
  { value: 'sv_video', label: t('creatives.types.sv_video') },
  { value: 'dss_display', label: t('creatives.types.dss_display') },
]);

const campaignOptions = computed(() => {
  const isDss = formState.creative_type === 'dss_display';
  const targetCampaignType =
    formState.creative_type === 'sb_banner'
      ? 'sponsored_brands'
      : formState.creative_type === 'sv_video'
        ? 'sponsored_videos'
        : 'dss';

  const filtered = props.campaigns
    .filter((c) => {
      if (formState.ad_account_id && c.ad_account_id !== formState.ad_account_id) {
        return false;
      }
      if (isDss) {
        return c.campaign_type === 'dss';
      }
      return c.campaign_type === 'sponsored_brands' || c.campaign_type === 'sponsored_videos';
    })
    .slice()
    .sort((a, b) => {
      const aMatch = a.campaign_type === targetCampaignType ? 0 : 1;
      const bMatch = b.campaign_type === targetCampaignType ? 0 : 1;
      if (aMatch !== bMatch) {
        return aMatch - bMatch;
      }
      return a.name.localeCompare(b.name);
    });

  const list = filtered.map((c) => {
    const typeTag =
      c.campaign_type === 'sponsored_brands'
        ? 'SB'
        : c.campaign_type === 'sponsored_videos'
          ? 'SV'
          : c.campaign_type.toUpperCase();
    return {
      value: c.id,
      label: `[${typeTag}] ${c.name}`,
    };
  });

  if (
    activeCreative.value?.campaign_id &&
    !list.some((item) => item.value === activeCreative.value?.campaign_id)
  ) {
    list.unshift({
      value: activeCreative.value.campaign_id,
      label: activeCreative.value.campaign_name || `#${activeCreative.value.campaign_id}`,
    });
  }

  return list;
});

const formatOptions = computed(() => {
  if (formState.creative_type === 'sv_video') {
    return [
      { value: 'mp4', label: 'MP4' },
      { value: 'mov', label: 'MOV' },
    ];
  }
  if (formState.creative_type === 'dss_display') {
    return [
      { value: 'png', label: 'PNG' },
      { value: 'jpg', label: 'JPG' },
      { value: 'jpeg', label: 'JPEG' },
      { value: 'gif', label: 'GIF' },
      { value: 'webp', label: 'WEBP' },
    ];
  }
  return [
    { value: 'png', label: 'PNG' },
    { value: 'jpg', label: 'JPG' },
    { value: 'jpeg', label: 'JPEG' },
  ];
});

const headlineMaxLength = computed<number>(() =>
  formState.creative_type === 'sb_banner'
    ? CREATIVE_SPEC_DEFAULTS.sb_banner.maxHeadlineLength
    : 60,
);

const brandMaxLength = CREATIVE_SPEC_DEFAULTS.sb_banner.maxBrandNameLength;

const headlineLength = computed<number>(() => formState.headline.trim().length);
const brandNameLength = computed<number>(() => formState.brand_name.trim().length);

function gcd(a: number, b: number): number {
  let x = Math.abs(Math.round(a));
  let y = Math.abs(Math.round(b));
  while (y !== 0) {
    const temp = y;
    y = x % y;
    x = temp;
  }
  return x || 1;
}

const computedAspectRatio = computed<string | null>(() => {
  const w = formState.width;
  const h = formState.height;
  if (!w || !h || w <= 0 || h <= 0) {
    return null;
  }
  if (Math.abs(w / h - 16 / 9) < 0.02) {
    return '16:9';
  }
  const divisor = gcd(w, h);
  return `${Math.round(w / divisor)}:${Math.round(h / divisor)}`;
});

const fileSizeMbDisplay = computed<string | null>(() => {
  const kb = formState.file_size_kb;
  if (kb === null || !Number.isFinite(kb) || kb <= 0) {
    return null;
  }
  return (kb / 1024).toFixed(2);
});

function isValidHttpsUrl(raw: string): boolean {
  const trimmed = raw.trim();
  if (!trimmed || !/^https:\/\//i.test(trimmed)) {
    return false;
  }
  try {
    const parsed = new URL(trimmed);
    return parsed.protocol === 'https:' && parsed.hostname.length > 0;
  } catch {
    return false;
  }
}

function findMatchedProhibitedClaim(values: string[]): string | null {
  for (const text of values) {
    const lower = text.toLowerCase();
    for (const term of PROHIBITED_CLAIMS) {
      if (lower.includes(term)) {
        return term;
      }
    }
  }
  return null;
}

const specChecklist = computed<CreativeSpecCheckItem[]>(() => {
  const isZh = appStore.locale === 'zh-CN';
  const type = formState.creative_type;
  const w = formState.width ?? 0;
  const h = formState.height ?? 0;
  const kb = formState.file_size_kb ?? 0;
  const fmt = formState.format.trim().toLowerCase();
  const duration = formState.duration_sec;
  const nameTrimmed = formState.name.trim();
  const headlineTrimmed = formState.headline.trim();
  const brandTrimmed = formState.brand_name.trim();

  const checks: CreativeSpecCheckItem[] = [];

  if (type === 'sb_banner') {
    const spec = CREATIVE_SPEC_DEFAULTS.sb_banner;
    const resPassed = w >= spec.minWidth && h >= spec.minHeight;
    checks.push({
      key: 'resolution',
      passed: resPassed,
      status: resPassed ? 'pass' : 'fail',
      expected: `>= ${spec.minWidth} × ${spec.minHeight} px`,
      actual: w > 0 && h > 0 ? `${w} × ${h} px` : '--',
      message: isZh
        ? resPassed
          ? `分辨率满足 SB 横幅最低要求 (${w}×${h})`
          : `SB 横幅分辨率需至少 ${spec.minWidth}×${spec.minHeight} px`
        : resPassed
          ? `Resolution meets SB minimum (${w}x${h})`
          : `SB banner requires at least ${spec.minWidth}x${spec.minHeight} px`,
    });

    const formatOk = (spec.allowedFormats as readonly string[]).includes(fmt);
    const sizeOk = kb > 0 && kb <= spec.maxFileSizeKb;
    const filePassed = formatOk && sizeOk;
    checks.push({
      key: 'file_size',
      passed: filePassed,
      status: filePassed ? 'pass' : 'fail',
      expected: `<= ${spec.maxFileSizeKb.toLocaleString()} KB (${spec.allowedFormats.join('/').toUpperCase()})`,
      actual: `${kb > 0 ? kb.toLocaleString() : 0} KB (${fmt ? fmt.toUpperCase() : '--'})`,
      message: isZh
        ? filePassed
          ? `文件格式与体积符合规范 (${fmt.toUpperCase()} · ${kb} KB)`
          : `文件需为 JPG/JPEG/PNG 且不超过 ${spec.maxFileSizeKb} KB`
        : filePassed
          ? `Format & file size comply (${fmt.toUpperCase()} · ${kb} KB)`
          : `Requires JPG/JPEG/PNG <= ${spec.maxFileSizeKb} KB`,
    });

    const headlineOk = headlineTrimmed.length >= 5 && headlineTrimmed.length <= spec.maxHeadlineLength;
    const brandOk = brandTrimmed.length >= 2 && brandTrimmed.length <= spec.maxBrandNameLength;
    const textPassed = headlineOk && brandOk;
    checks.push({
      key: 'headline_length',
      passed: textPassed,
      status: textPassed ? 'pass' : 'fail',
      expected: `Headline 5~${spec.maxHeadlineLength} / Brand 2~${spec.maxBrandNameLength}`,
      actual: `${headlineTrimmed.length} / ${brandTrimmed.length}`,
      message: isZh
        ? textPassed
          ? `主标题 (${headlineTrimmed.length}/${spec.maxHeadlineLength}) 与品牌名 (${brandTrimmed.length}/${spec.maxBrandNameLength}) 合规`
          : `主标题需 5~${spec.maxHeadlineLength} 字符且品牌名需 2~${spec.maxBrandNameLength} 字符`
        : textPassed
          ? `Headline (${headlineTrimmed.length}/${spec.maxHeadlineLength}) & brand (${brandTrimmed.length}/${spec.maxBrandNameLength}) valid`
          : `Headline must be 5-${spec.maxHeadlineLength} chars and brand 2-${spec.maxBrandNameLength} chars`,
    });
  } else if (type === 'sv_video') {
    const spec = CREATIVE_SPEC_DEFAULTS.sv_video;
    const resPassed = w >= spec.minWidth && h >= spec.minHeight;
    checks.push({
      key: 'resolution',
      passed: resPassed,
      status: resPassed ? 'pass' : 'fail',
      expected: `>= ${spec.minWidth} × ${spec.minHeight} px`,
      actual: w > 0 && h > 0 ? `${w} × ${h} px` : '--',
      message: isZh
        ? resPassed
          ? `视频分辨率达到 720p+ 规范 (${w}×${h})`
          : `SV 视频分辨率需至少 ${spec.minWidth}×${spec.minHeight} px`
        : resPassed
          ? `Video resolution meets 720p+ standard (${w}x${h})`
          : `SV video requires at least ${spec.minWidth}x${spec.minHeight} px`,
    });

    const ratioPassed = computedAspectRatio.value === spec.aspectRatio;
    checks.push({
      key: 'aspect_ratio',
      passed: ratioPassed,
      status: ratioPassed ? 'pass' : 'fail',
      expected: spec.aspectRatio,
      actual: computedAspectRatio.value ?? '--',
      message: isZh
        ? ratioPassed
          ? '画面宽高比符合 16:9 横版规范'
          : 'SV 视频必须为 16:9 横版比例'
        : ratioPassed
          ? 'Aspect ratio matches 16:9 widescreen requirement'
          : 'SV video must use a 16:9 aspect ratio',
    });

    const durVal = duration ?? 0;
    const durPassed =
      duration !== null &&
      Number.isFinite(duration) &&
      durVal >= spec.minDurationSec &&
      durVal <= spec.maxDurationSec;
    checks.push({
      key: 'duration',
      passed: durPassed,
      status: durPassed ? 'pass' : 'fail',
      expected: `${spec.minDurationSec}~${spec.maxDurationSec} s`,
      actual: duration !== null ? `${duration} s` : '--',
      message: isZh
        ? durPassed
          ? `视频时长符合 ${spec.minDurationSec}~${spec.maxDurationSec} 秒区间`
          : `SV 视频时长必须在 ${spec.minDurationSec}~${spec.maxDurationSec} 秒之间`
        : durPassed
          ? `Video duration is within ${spec.minDurationSec}-${spec.maxDurationSec}s`
          : `SV video duration must be between ${spec.minDurationSec} and ${spec.maxDurationSec} seconds`,
    });

    const formatOk = (spec.allowedFormats as readonly string[]).includes(fmt);
    const sizeOk = kb > 0 && kb <= spec.maxFileSizeKb;
    const filePassed = formatOk && sizeOk;
    checks.push({
      key: 'file_size',
      passed: filePassed,
      status: filePassed ? 'pass' : 'fail',
      expected: `<= ${spec.maxFileSizeKb.toLocaleString()} KB (${spec.allowedFormats.join('/').toUpperCase()})`,
      actual: `${kb > 0 ? kb.toLocaleString() : 0} KB (${fmt ? fmt.toUpperCase() : '--'})`,
      message: isZh
        ? filePassed
          ? `视频格式与体积合规 (${fmt.toUpperCase()} · ${kb.toLocaleString()} KB)`
          : `视频需为 MP4/MOV 且不超过 ${spec.maxFileSizeKb.toLocaleString()} KB`
        : filePassed
          ? `Video format & file size comply (${fmt.toUpperCase()} · ${kb.toLocaleString()} KB)`
          : `Requires MP4/MOV <= ${spec.maxFileSizeKb.toLocaleString()} KB`,
    });

    const headlineOk = headlineTrimmed.length >= 1 && headlineTrimmed.length <= 60;
    const brandOk = brandTrimmed.length >= 2 && brandTrimmed.length <= brandMaxLength;
    const textPassed = headlineOk && brandOk;
    checks.push({
      key: 'headline_length',
      passed: textPassed,
      status: textPassed ? 'pass' : 'fail',
      expected: `Headline 1~60 / Brand 2~${brandMaxLength}`,
      actual: `${headlineTrimmed.length} / ${brandTrimmed.length}`,
      message: isZh
        ? textPassed
          ? `视频标题 (${headlineTrimmed.length}/60) 与品牌名 (${brandTrimmed.length}/${brandMaxLength}) 合规`
          : `视频标题需 1~60 字符且品牌名需 2~${brandMaxLength} 字符`
        : textPassed
          ? `Headline (${headlineTrimmed.length}/60) & brand (${brandTrimmed.length}/${brandMaxLength}) valid`
          : `Headline must be 1-60 chars and brand 2-${brandMaxLength} chars`,
    });
  } else if (type === 'dss_display') {
    const namePassed = nameTrimmed.length > 0;
    checks.push({
      key: 'name',
      passed: namePassed,
      status: namePassed ? 'pass' : 'fail',
      expected: isZh ? '非空素材名称' : 'Non-empty name',
      actual: namePassed ? nameTrimmed : '--',
      message: isZh
        ? namePassed
          ? '创意名称已填写'
          : '创意名称不能为空'
        : namePassed
          ? 'Creative name is present'
          : 'Creative name is required',
    });

    const dimsPositive = w > 0 && h > 0;
    const sizeKey = dimsPositive ? `${w}x${h}` : '';
    const resPassed =
      dimsPositive && (DSS_ALLOWED_SIZES as readonly string[]).includes(sizeKey);
    checks.push({
      key: 'resolution',
      passed: resPassed,
      status: resPassed ? 'pass' : 'fail',
      expected: DSS_ALLOWED_SIZES.join(', '),
      actual: dimsPositive ? `${w} × ${h} px` : '--',
      message: isZh
        ? resPassed
          ? `展示创意尺寸符合 DSS 规范 (${w}×${h})`
          : `DSS 展示尺寸须为以下标准尺寸之一：${DSS_ALLOWED_SIZES.join(', ')}`
        : resPassed
          ? `Display creative dimensions (${w}x${h}) match allowed DSS sizes`
          : `Display dimensions must be one of: ${DSS_ALLOWED_SIZES.join(', ')}`,
    });

    const sizePassed = kb > 0 && kb <= DSS_MAX_FILE_SIZE_KB;
    checks.push({
      key: 'file_size',
      passed: sizePassed,
      status: sizePassed ? 'pass' : 'fail',
      expected: `<= ${DSS_MAX_FILE_SIZE_KB.toLocaleString()} KB`,
      actual: kb > 0 ? `${kb.toLocaleString()} KB` : '--',
      message: isZh
        ? sizePassed
          ? `文件体积符合规范 (${kb.toLocaleString()} KB <= ${DSS_MAX_FILE_SIZE_KB.toLocaleString()} KB)`
          : `文件大小须在 1~${DSS_MAX_FILE_SIZE_KB.toLocaleString()} KB 之间`
        : sizePassed
          ? `File size (${kb.toLocaleString()} KB) is within ${DSS_MAX_FILE_SIZE_KB.toLocaleString()} KB limit`
          : `File size must be > 0 and <= ${DSS_MAX_FILE_SIZE_KB.toLocaleString()} KB`,
    });

    const formatPassed =
      fmt === '' || (DSS_ALLOWED_FORMATS as readonly string[]).includes(fmt);
    checks.push({
      key: 'format',
      passed: formatPassed,
      status: formatPassed ? 'pass' : 'fail',
      expected: DSS_ALLOWED_FORMATS.join('/').toUpperCase(),
      actual: fmt ? fmt.toUpperCase() : '--',
      message: isZh
        ? formatPassed
          ? fmt
            ? `图片格式符合 DSS 展示规范 (${fmt.toUpperCase()})`
            : '未指定冲突格式'
          : `DSS 展示创意格式必须为 ${DSS_ALLOWED_FORMATS.join('/').toUpperCase()}`
        : formatPassed
          ? fmt
            ? `Image format (${fmt.toUpperCase()}) complies with DSS display specs`
            : 'No conflicting format specified'
          : `DSS display format must be ${DSS_ALLOWED_FORMATS.join('/').toUpperCase()}`,
    });
  } else {
    const headlineOk = headlineTrimmed.length <= 60;
    checks.push({
      key: 'headline_length',
      passed: headlineOk,
      status: headlineOk ? 'pass' : 'warn',
      expected: '<= 60 chars',
      actual: `${headlineTrimmed.length} chars`,
      message: isZh ? '标题长度检查' : 'Headline length check',
    });
  }

  const matchedClaim = findMatchedProhibitedClaim([
    formState.headline,
    formState.brand_name,
    formState.name,
  ]);
  const isAllCapsShouting =
    headlineTrimmed.length >= 4 &&
    /[A-Za-z]/.test(headlineTrimmed) &&
    headlineTrimmed === headlineTrimmed.toUpperCase() &&
    headlineTrimmed !== headlineTrimmed.toLowerCase();
  const claimsPassed = matchedClaim === null && !isAllCapsShouting;
  checks.push({
    key: 'prohibited_claims',
    passed: claimsPassed,
    status: claimsPassed ? 'pass' : 'fail',
    expected: isZh ? '无违禁词/全大写' : 'No prohibited claims / all-caps',
    actual:
      matchedClaim ??
      (isAllCapsShouting ? 'ALL CAPS' : isZh ? '合规' : 'Clean'),
    message: isZh
      ? claimsPassed
        ? '未检测到广告违禁词、绝对化声明或全大写标题'
        : matchedClaim
          ? `检测到违禁词「${matchedClaim}」，请移除后再提审`
          : '主标题不能全部使用大写字母，请调整大小写'
      : claimsPassed
        ? 'No prohibited marketing claims or all-caps shouting detected'
        : matchedClaim
          ? `Prohibited claim detected ("${matchedClaim}")`
          : 'Headline cannot be all-uppercase shouting',
  });

  const mediaHttpsOk = isValidHttpsUrl(formState.media_url);
  const clickHttpsOk = isValidHttpsUrl(formState.click_url);
  const logoTrimmed = formState.logo_url.trim();
  const logoHttpsOk =
    type === 'sb_banner'
      ? isValidHttpsUrl(logoTrimmed)
      : logoTrimmed === '' || isValidHttpsUrl(logoTrimmed);
  const urlsPassed = mediaHttpsOk && clickHttpsOk && logoHttpsOk;

  const missingOrBadUrls: string[] = [];
  if (!mediaHttpsOk) missingOrBadUrls.push('media_url');
  if (!clickHttpsOk) missingOrBadUrls.push('click_url');
  if (!logoHttpsOk) missingOrBadUrls.push('logo_url');

  checks.push({
    key: 'https_urls',
    passed: urlsPassed,
    status: urlsPassed ? 'pass' : 'fail',
    expected: type === 'sb_banner' ? 'Logo + Media + Click HTTPS' : 'Media + Click HTTPS',
    actual: urlsPassed ? 'HTTPS OK' : missingOrBadUrls.join(', '),
    message: isZh
      ? urlsPassed
        ? '所有素材与落地页链接均为有效的 HTTPS 协议'
        : `以下链接需为有效的 https:// 地址：${missingOrBadUrls.join(', ')}`
      : urlsPassed
        ? 'All required creative and landing URLs use valid HTTPS'
        : `Valid https:// URL required for: ${missingOrBadUrls.join(', ')}`,
  });

  return checks;
});

const allChecksPassed = computed<boolean>(() =>
  specChecklist.value.every((item) => item.passed),
);

const canSubmitAction = computed<boolean>(() => {
  if (!activeCreative.value) {
    return true;
  }
  return (
    activeCreative.value.review_status === 'draft' ||
    activeCreative.value.review_status === 'rejected'
  );
});

const formRules = computed<Record<string, Rule[]>>(() => ({
  ad_account_id: [
    { required: true, message: t('creatives.fields.adAccount'), trigger: 'change' },
  ],
  creative_type: [
    { required: true, message: t('creatives.fields.creativeType'), trigger: 'change' },
  ],
  name: [
    { required: true, whitespace: true, message: t('creatives.fields.namePlaceholder'), trigger: 'blur' },
  ],
}));

function resetToDefaultsForCreate(): void {
  formState.ad_account_id = props.defaultAdAccountId ?? props.adAccounts[0]?.id;
  formState.campaign_id = undefined;
  formState.creative_type = 'sb_banner';
  formState.name = '';
  formState.brand_name = '';
  formState.headline = '';
  formState.logo_url = '';
  formState.media_url = '';
  formState.click_url = '';
  formState.width = CREATIVE_SPEC_DEFAULTS.sb_banner.minWidth;
  formState.height = CREATIVE_SPEC_DEFAULTS.sb_banner.minHeight;
  formState.duration_sec = null;
  formState.file_size_kb = 480;
  formState.format = 'png';
}

function hydrateFromCreative(item: AdCreativeItem): void {
  const meta = item.media_meta ?? {};
  formState.ad_account_id = item.ad_account_id;
  formState.campaign_id = item.campaign_id ?? undefined;
  formState.creative_type = item.creative_type;
  formState.name = item.name;
  formState.brand_name = item.brand_name ?? '';
  formState.headline = item.headline ?? '';
  formState.logo_url = item.logo_url ?? '';
  formState.media_url = item.media_url ?? '';
  formState.click_url = item.click_url ?? '';
  formState.width = typeof meta.width === 'number' ? meta.width : Number(meta.width) || null;
  formState.height = typeof meta.height === 'number' ? meta.height : Number(meta.height) || null;
  formState.duration_sec =
    meta.duration_sec !== null && meta.duration_sec !== undefined
      ? Number(meta.duration_sec)
      : null;
  formState.file_size_kb =
    meta.file_size_kb !== null && meta.file_size_kb !== undefined
      ? Number(meta.file_size_kb)
      : null;
  formState.format = typeof meta.format === 'string' ? meta.format : '';
}

watch(
  [() => props.open, () => props.creative],
  ([isOpen, item]) => {
    if (!isOpen) {
      return;
    }
    sessionCreative.value = item ?? null;
    if (item) {
      hydrateFromCreative(item);
    } else {
      resetToDefaultsForCreate();
    }
    formRef.value?.clearValidate();
  },
  { immediate: true },
);

watch(
  () => formState.ad_account_id,
  (nextAccountId) => {
    if (!nextAccountId || !formState.campaign_id) {
      return;
    }
    const belongs = props.campaigns.some(
      (c) => c.id === formState.campaign_id && c.ad_account_id === nextAccountId,
    );
    if (!belongs && activeCreative.value?.campaign_id !== formState.campaign_id) {
      formState.campaign_id = undefined;
    }
  },
);

watch(
  () => formState.creative_type,
  (nextType) => {
    if (isEditMode.value || !formState.campaign_id) {
      return;
    }
    const selected = props.campaigns.find((c) => c.id === formState.campaign_id);
    if (!selected) {
      return;
    }
    const valid =
      nextType === 'dss_display'
        ? selected.campaign_type === 'dss'
        : selected.campaign_type !== 'dss';
    if (!valid) {
      formState.campaign_id = undefined;
    }
  },
);

function handleCreativeTypeChange(nextType: unknown): void {
  if (isEditMode.value) {
    return;
  }
  if (nextType === 'sv_video') {
    formState.width = 1920;
    formState.height = 1080;
    formState.duration_sec = 15;
    formState.file_size_kb = 12800;
    formState.format = 'mp4';
  } else if (nextType === 'dss_display') {
    formState.width = 300;
    formState.height = 250;
    formState.duration_sec = null;
    formState.file_size_kb = 240;
    formState.format = 'png';
  } else if (nextType === 'sb_banner') {
    formState.width = 1200;
    formState.height = 628;
    formState.duration_sec = null;
    formState.file_size_kb = 480;
    formState.format = 'png';
  }
}

function applyDssSizePreset(width: number, height: number): void {
  formState.width = width;
  formState.height = height;
  formState.duration_sec = null;
  if (!formState.file_size_kb || formState.file_size_kb > DSS_MAX_FILE_SIZE_KB) {
    formState.file_size_kb = 240;
  }
  if (!(DSS_ALLOWED_FORMATS as readonly string[]).includes(formState.format.trim().toLowerCase())) {
    formState.format = 'png';
  }
}

function applyCompliantPreset(): void {
  if (formState.creative_type === 'sv_video') {
    formState.width = 1920;
    formState.height = 1080;
    formState.duration_sec = 15;
    formState.file_size_kb = 12800;
    formState.format = 'mp4';
  } else if (formState.creative_type === 'dss_display') {
    applyDssSizePreset(300, 250);
  } else {
    formState.width = 1200;
    formState.height = 628;
    formState.duration_sec = null;
    formState.file_size_kb = 480;
    formState.format = 'png';
  }
}

function buildPayload(): AdCreativePayload {
  const fmt = formState.format.trim().toLowerCase() || null;
  const mimeLookup: Record<string, string> = {
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
    png: 'image/png',
    gif: 'image/gif',
    webp: 'image/webp',
    mp4: 'video/mp4',
    mov: 'video/quicktime',
  };

  const mediaMeta: CreativeMediaMeta = {
    ...(activeCreative.value?.media_meta ?? {}),
    width: formState.width,
    height: formState.height,
    aspect_ratio: computedAspectRatio.value,
    duration_sec: formState.creative_type === 'sv_video' ? formState.duration_sec : null,
    file_size_kb: formState.file_size_kb,
    file_size_mb: fileSizeMbDisplay.value ? Number(fileSizeMbDisplay.value) : null,
    format: fmt,
    mime_type: fmt ? mimeLookup[fmt] ?? activeCreative.value?.media_meta?.mime_type ?? null : null,
  };

  return {
    ad_account_id: formState.ad_account_id as number,
    campaign_id: formState.campaign_id ?? null,
    creative_type: formState.creative_type,
    name: formState.name.trim(),
    brand_name: formState.brand_name.trim() || null,
    headline: formState.headline.trim() || null,
    logo_url: formState.logo_url.trim() || null,
    media_url: formState.media_url.trim() || null,
    click_url: formState.click_url.trim() || null,
    media_meta: mediaMeta,
  };
}

async function persistDraft(): Promise<AdCreativeItem | null> {
  try {
    await formRef.value?.validate();
  } catch {
    return null;
  }
  if (!formState.ad_account_id) {
    return null;
  }

  const payload = buildPayload();
  let saved: AdCreativeItem;
  if (sessionCreative.value) {
    saved = await updateCreative(sessionCreative.value.id, payload);
  } else {
    saved = await createCreative(payload);
  }
  sessionCreative.value = saved;
  emit('saved', saved);
  return saved;
}

async function handleSaveOnly(): Promise<void> {
  if (saving.value || savingAndSubmitting.value) {
    return;
  }
  saving.value = true;
  const wasEditing = Boolean(sessionCreative.value);
  try {
    const saved = await persistDraft();
    if (!saved) {
      return;
    }
    message.success(wasEditing ? t('common.updateSuccess') : t('common.createSuccess'));
    emit('update:open', false);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    saving.value = false;
  }
}

async function handleSaveAndSubmit(): Promise<void> {
  if (saving.value || savingAndSubmitting.value) {
    return;
  }
  savingAndSubmitting.value = true;
  try {
    const saved = await persistDraft();
    if (!saved) {
      return;
    }
    const submitted = await submitCreative(saved.id);
    sessionCreative.value = submitted;
    emit('saved', submitted);
    message.success(t('creatives.actions.submitSuccess'));
    emit('update:open', false);
  } catch (err: unknown) {
    message.error(extractApiError(err).message || t('common.requestFailed'));
  } finally {
    savingAndSubmitting.value = false;
  }
}

function resolveCheckTitle(key: string): string {
  if (key === 'name') {
    return t('creatives.fields.name');
  }
  if (key === 'format') {
    return t('creatives.mediaFields.format');
  }
  const path = `creatives.specs.checks.${key}`;
  return te(path) ? t(path) : key;
}
</script>

<template>
  <a-drawer
    :open="open"
    :title="isEditMode ? t('creatives.edit') : t('creatives.create')"
    :width="740"
    :destroy-on-close="true"
    @close="emit('update:open', false)"
  >
    <a-alert
      v-if="isRejectedCreative && activeCreative"
      type="error"
      show-icon
      class="rejected-alert"
      :message="t('creatives.fields.rejectionReason')"
    >
      <template #description>
        <div>
          {{
            t('creatives.reviewDrawer.rejectedNotice', {
              reason: activeCreative.rejection_reason || '--',
            })
          }}
        </div>
        <div class="rejected-draft-hint">
          {{
            appStore.locale === 'zh-CN'
              ? '保存修改后审核状态将自动重置为「草稿 (Draft)」，随后可重新提审。'
              : 'Saving changes resets the status to Draft so you can resubmit for review.'
          }}
        </div>
      </template>
    </a-alert>

    <a-form ref="formRef" layout="vertical" :model="formState" :rules="formRules">
      <div class="form-grid-2">
        <a-form-item :label="t('creatives.fields.adAccount')" name="ad_account_id">
          <a-select
            v-model:value="formState.ad_account_id"
            :options="accountOptions"
            :disabled="isEditMode"
            show-search
            option-filter-prop="label"
          />
        </a-form-item>

        <a-form-item :label="t('creatives.fields.creativeType')" name="creative_type">
          <a-select
            v-model:value="formState.creative_type"
            :options="creativeTypeOptions"
            :disabled="isEditMode"
            @change="handleCreativeTypeChange"
          />
        </a-form-item>
      </div>

      <div class="form-grid-2">
        <a-form-item :label="t('creatives.fields.name')" name="name">
          <a-input
            v-model:value="formState.name"
            :placeholder="t('creatives.fields.namePlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('creatives.fields.campaign')" name="campaign_id">
          <a-select
            v-model:value="formState.campaign_id"
            :options="campaignOptions"
            allow-clear
            show-search
            option-filter-prop="label"
            :placeholder="t('ads.common.campaign')"
          />
        </a-form-item>
      </div>

      <div class="form-grid-2">
        <a-form-item name="brand_name">
          <template #label>
            <div class="label-with-counter">
              <span>{{ t('creatives.fields.brandName') }}</span>
              <span
                class="char-counter tabular-nums"
                :class="{ 'is-over': brandNameLength > brandMaxLength }"
              >
                {{ brandNameLength }} / {{ brandMaxLength }}
              </span>
            </div>
          </template>
          <a-input
            v-model:value="formState.brand_name"
            :placeholder="t('creatives.fields.brandNamePlaceholder')"
          />
        </a-form-item>

        <a-form-item name="headline">
          <template #label>
            <div class="label-with-counter">
              <span>{{ t('creatives.fields.headline') }}</span>
              <span
                class="char-counter tabular-nums"
                :class="{ 'is-over': headlineLength > headlineMaxLength }"
              >
                {{ headlineLength }} / {{ headlineMaxLength }}
              </span>
            </div>
          </template>
          <a-input
            v-model:value="formState.headline"
            :placeholder="t('creatives.fields.headlinePlaceholder')"
          />
        </a-form-item>
      </div>

      <div class="form-grid-2">
        <a-form-item :label="t('creatives.fields.logoUrl')" name="logo_url">
          <a-input
            v-model:value="formState.logo_url"
            class="mono-text"
            :placeholder="t('creatives.fields.logoUrlPlaceholder')"
          />
        </a-form-item>

        <a-form-item :label="t('creatives.fields.clickUrl')" name="click_url">
          <a-input
            v-model:value="formState.click_url"
            class="mono-text"
            :placeholder="t('creatives.fields.clickUrlPlaceholder')"
          />
        </a-form-item>
      </div>

      <a-form-item :label="t('creatives.fields.mediaUrl')" name="media_url">
        <a-input
          v-model:value="formState.media_url"
          class="mono-text"
          :placeholder="t('creatives.fields.mediaUrlPlaceholder')"
        />
      </a-form-item>

      <div class="section-card">
        <div class="section-header">
          <div>
            <div class="section-title">{{ t('creatives.fields.mediaMeta') }}</div>
            <div class="section-sub">
              {{
                formState.creative_type === 'sv_video'
                  ? t('creatives.specs.svVideoSpecHint')
                  : formState.creative_type === 'dss_display'
                    ? `${t('dss.creativeSpecs.allowedSizes')} · ${t('dss.creativeSpecs.maxFileSize')}`
                    : t('creatives.specs.sbBannerSpecHint')
              }}
            </div>
          </div>
          <a-button size="small" type="dashed" @click="applyCompliantPreset">
            <template #icon><ThunderboltOutlined /></template>
            {{
              formState.creative_type === 'sv_video'
                ? '1920×1080 · 15s · MP4'
                : formState.creative_type === 'dss_display'
                  ? '300×250 · PNG · 240KB'
                  : '1200×628 · PNG · 480KB'
            }}
          </a-button>
        </div>

        <div v-if="formState.creative_type === 'dss_display'" class="dss-presets-row">
          <span class="dss-presets-label">{{ t('dss.creativeSpecs.title') }}:</span>
          <div class="dss-presets-btns">
            <a-button
              v-for="preset in DSS_STANDARD_SIZE_PRESETS"
              :key="preset.label"
              size="small"
              class="tabular-nums"
              :type="
                formState.width === preset.width && formState.height === preset.height
                  ? 'primary'
                  : 'default'
              "
              :ghost="formState.width === preset.width && formState.height === preset.height"
              @click="applyDssSizePreset(preset.width, preset.height)"
            >
              {{ preset.label }}
            </a-button>
          </div>
        </div>

        <div class="media-grid">
          <a-form-item :label="t('creatives.mediaFields.width')" class="compact-form-item">
            <a-input-number
              v-model:value="formState.width"
              :min="1"
              :max="10000"
              :precision="0"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item :label="t('creatives.mediaFields.height')" class="compact-form-item">
            <a-input-number
              v-model:value="formState.height"
              :min="1"
              :max="10000"
              :precision="0"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item
            v-if="formState.creative_type === 'sv_video'"
            :label="t('creatives.mediaFields.durationSec')"
            class="compact-form-item"
          >
            <a-input-number
              v-model:value="formState.duration_sec"
              :min="1"
              :max="600"
              :precision="0"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item :label="t('creatives.mediaFields.fileSizeKb')" class="compact-form-item">
            <a-input-number
              v-model:value="formState.file_size_kb"
              :min="1"
              :max="2000000"
              :precision="0"
              class="full-width-num tabular-nums"
            />
          </a-form-item>

          <a-form-item :label="t('creatives.mediaFields.format')" class="compact-form-item">
            <a-select
              v-model:value="formState.format"
              :options="formatOptions"
              allow-clear
            />
          </a-form-item>
        </div>

        <div class="meta-computed-row tabular-nums">
          <span>
            {{ t('creatives.mediaFields.aspectRatio') }}:
            <strong>{{ computedAspectRatio || '--' }}</strong>
          </span>
          <span>
            {{ t('creatives.mediaFields.fileSizeMb') }}:
            <strong>{{ fileSizeMbDisplay ? `${fileSizeMbDisplay} MB` : '--' }}</strong>
          </span>
        </div>
      </div>

      <div class="section-card checklist-card">
        <div class="section-header">
          <div>
            <div class="section-title">{{ t('creatives.specs.title') }}</div>
            <div class="section-sub">{{ t('creatives.specs.subtitle') }}</div>
          </div>
          <a-tag :color="allChecksPassed ? 'success' : 'error'" class="status-pill">
            {{ allChecksPassed ? t('creatives.specs.passed') : t('creatives.specs.failed') }}
          </a-tag>
        </div>

        <a-alert
          :type="allChecksPassed ? 'success' : 'warning'"
          show-icon
          class="checklist-banner"
          :message="
            allChecksPassed ? t('creatives.specs.allPassed') : t('creatives.specs.hasFailures')
          "
        />

        <div class="checklist-rows">
          <div v-for="chk in specChecklist" :key="chk.key" class="checklist-row">
            <div class="check-left">
              <CheckCircleFilled v-if="chk.passed" class="icon-pass" />
              <ExclamationCircleFilled v-else-if="chk.status === 'warn'" class="icon-warn" />
              <CloseCircleFilled v-else class="icon-fail" />
              <div class="check-text-block">
                <div class="check-title">{{ resolveCheckTitle(chk.key) }}</div>
                <div class="check-msg">{{ chk.message }}</div>
              </div>
            </div>
            <div class="check-metrics tabular-nums">
              <span v-if="chk.actual" class="metric-actual">{{ chk.actual }}</span>
              <span v-if="chk.expected" class="metric-expected">{{ chk.expected }}</span>
            </div>
          </div>
        </div>
      </div>
    </a-form>

    <template #footer>
      <div class="drawer-footer">
        <a-button @click="emit('update:open', false)">{{ t('common.cancel') }}</a-button>
        <a-button
          v-permission="'ads.creatives.manage'"
          :type="canSubmitAction ? 'default' : 'primary'"
          :loading="saving"
          :disabled="savingAndSubmitting"
          @click="handleSaveOnly"
        >
          {{ t('common.save') }}
        </a-button>
        <a-button
          v-if="canSubmitAction"
          v-permission="'ads.creatives.manage'"
          type="primary"
          :loading="savingAndSubmitting"
          :disabled="saving"
          @click="handleSaveAndSubmit"
        >
          {{ isRejectedCreative ? t('creatives.actions.resubmit') : t('creatives.actions.submit') }}
        </a-button>
      </div>
    </template>
  </a-drawer>
</template>

<style scoped>
.rejected-alert {
  margin-bottom: 14px;
}

.rejected-draft-hint {
  margin-top: 4px;
  font-size: 12px;
  font-weight: 600;
}

.form-grid-2 {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.label-with-counter {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
}

.char-counter {
  font-size: 11px;
  color: var(--text-muted);
}

.char-counter.is-over {
  color: var(--status-danger);
  font-weight: 600;
}

.section-card {
  padding: 12px 14px;
  margin-bottom: 14px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border-subtle);
  background-color: var(--bg-surface-subtle);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.section-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}

.section-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
}

.section-sub {
  font-size: 11px;
  color: var(--text-secondary);
}

.media-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: 10px;
}

.compact-form-item {
  margin-bottom: 0;
}

.full-width-num {
  width: 100%;
}

.full-width-num :deep(.ant-input-number-input) {
  text-align: right;
  font-variant-numeric: tabular-nums;
}

.meta-computed-row {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  font-size: 12px;
  color: var(--text-secondary);
  padding-top: 4px;
  border-top: 1px dashed var(--border-subtle);
}

.status-pill {
  margin: 0;
}

.checklist-banner {
  margin: 0;
}

.checklist-rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.checklist-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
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
  margin-top: 3px;
  font-size: 14px;
  flex-shrink: 0;
}

.icon-warn {
  color: var(--status-warning);
  margin-top: 3px;
  font-size: 14px;
  flex-shrink: 0;
}

.icon-fail {
  color: var(--status-danger);
  margin-top: 3px;
  font-size: 14px;
  flex-shrink: 0;
}

.check-text-block {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.check-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
}

.check-msg {
  font-size: 12px;
  color: var(--text-secondary);
}

.check-metrics {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  text-align: right;
  flex-shrink: 0;
  font-size: 11px;
}

.metric-actual {
  font-weight: 600;
  color: var(--text-primary);
}

.metric-expected {
  color: var(--text-muted);
}

.drawer-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.dss-presets-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 6px 8px;
  border-radius: var(--radius-sm);
  border: 1px dashed var(--border-subtle);
  background-color: var(--bg-surface);
}

.dss-presets-label {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-secondary);
}

.dss-presets-btns {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

@media (max-width: 640px) {
  .form-grid-2 {
    grid-template-columns: 1fr;
  }
}
</style>
