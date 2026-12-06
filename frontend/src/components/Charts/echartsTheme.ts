import type { TooltipComponentOption } from 'echarts';
import type { AnnotationEventType, QuadrantClassification } from '@/types/phase3';
import {
  formatCurrency,
  formatDecimal,
  formatNumber,
  formatPercent,
  getCurrencySymbol,
} from '@/utils/decimal';

export interface ChartThemeTokens {
  isDark: boolean;
  palette: string[];
  primaryColor: string;
  secondaryColor: string;
  successColor: string;
  warningColor: string;
  dangerColor: string;
  infoColor: string;
  violetColor: string;
  textPrimary: string;
  textSecondary: string;
  textMuted: string;
  surfaceBg: string;
  surfaceSubtleBg: string;
  gridLineColor: string;
  axisLineColor: string;
  tooltipBg: string;
  tooltipBorder: string;
  tooltipText: string;
  splitAreaColors: [string, string];
  quadrantColors: Record<
    QuadrantClassification,
    { color: string; softBg: string; border: string }
  >;
  annotationColors: Record<AnnotationEventType | string, string>;
}

function readCssVar(name: string, fallback: string): string {
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return fallback;
  }
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return value || fallback;
}

export function getChartThemeTokens(isDark: boolean): ChartThemeTokens {
  const primaryColor = readCssVar('--accent-primary', isDark ? '#3b82f6' : '#1677ff');
  const successColor = readCssVar('--status-success', isDark ? '#34d399' : '#10b981');
  const warningColor = readCssVar('--status-warning', isDark ? '#fbbf24' : '#f59e0b');
  const dangerColor = readCssVar('--status-danger', isDark ? '#f87171' : '#ef4444');
  const infoColor = isDark ? '#22d3ee' : '#06b6d4';
  const violetColor = isDark ? '#a78bfa' : '#7c3aed';
  const secondaryColor = isDark ? '#34d399' : '#10b981';

  const textPrimary = readCssVar('--text-primary', isDark ? '#f1f5f9' : '#0f172a');
  const textSecondary = readCssVar('--text-secondary', isDark ? '#94a3b8' : '#475569');
  const textMuted = readCssVar('--text-muted', isDark ? '#64748b' : '#94a3b8');
  const surfaceBg = readCssVar('--bg-surface', isDark ? '#111927' : '#ffffff');
  const surfaceSubtleBg = readCssVar('--bg-surface-subtle', isDark ? '#0f1724' : '#f8fafc');
  const gridLineColor = readCssVar('--chart-grid', isDark ? '#1e293b' : '#e2e8f0');
  const axisLineColor = readCssVar('--chart-axis', isDark ? '#64748b' : '#94a3b8');
  const tooltipBg = readCssVar(
    '--chart-tooltip-bg',
    isDark ? 'rgba(17, 25, 39, 0.96)' : 'rgba(255, 255, 255, 0.98)',
  );
  const tooltipBorder = readCssVar('--chart-tooltip-border', isDark ? '#334155' : '#cbd5e1');
  const tooltipText = textPrimary;

  return {
    isDark,
    palette: [
      primaryColor,
      successColor,
      warningColor,
      violetColor,
      infoColor,
      dangerColor,
      isDark ? '#f472b6' : '#ec4899',
    ],
    primaryColor,
    secondaryColor,
    successColor,
    warningColor,
    dangerColor,
    infoColor,
    violetColor,
    textPrimary,
    textSecondary,
    textMuted,
    surfaceBg,
    surfaceSubtleBg,
    gridLineColor,
    axisLineColor,
    tooltipBg,
    tooltipBorder,
    tooltipText,
    splitAreaColors: isDark
      ? ['rgba(148, 163, 184, 0.02)', 'rgba(15, 23, 42, 0.02)']
      : ['rgba(248, 250, 252, 0.65)', 'rgba(255, 255, 255, 0.4)'],
    quadrantColors: {
      star: {
        color: successColor,
        softBg: isDark ? 'rgba(52, 211, 153, 0.14)' : 'rgba(16, 185, 129, 0.10)',
        border: isDark ? 'rgba(52, 211, 153, 0.45)' : 'rgba(16, 185, 129, 0.35)',
      },
      potential: {
        color: primaryColor,
        softBg: isDark ? 'rgba(59, 130, 246, 0.16)' : 'rgba(22, 119, 255, 0.10)',
        border: isDark ? 'rgba(96, 165, 250, 0.45)' : 'rgba(22, 119, 255, 0.35)',
      },
      waste: {
        color: dangerColor,
        softBg: isDark ? 'rgba(248, 113, 113, 0.15)' : 'rgba(239, 68, 68, 0.10)',
        border: isDark ? 'rgba(248, 113, 113, 0.45)' : 'rgba(239, 68, 68, 0.35)',
      },
      observe: {
        color: warningColor,
        softBg: isDark ? 'rgba(251, 191, 36, 0.14)' : 'rgba(245, 158, 11, 0.10)',
        border: isDark ? 'rgba(251, 191, 36, 0.45)' : 'rgba(245, 158, 11, 0.35)',
      },
    },
    annotationColors: {
      manual_bid_change: primaryColor,
      manual_status_change: isDark ? '#38bdf8' : '#0284c7',
      budget_change: violetColor,
      rule_executed: infoColor,
      listing_price_change: warningColor,
      stockout: dangerColor,
      lost_buy_box: isDark ? '#fb7185' : '#e11d48',
      external_sync: successColor,
    },
  };
}

export function buildBaseTooltipConfig(
  tokens: ChartThemeTokens,
  extra?: TooltipComponentOption,
): TooltipComponentOption {
  return {
    confine: true,
    backgroundColor: tokens.tooltipBg,
    borderColor: tokens.tooltipBorder,
    borderWidth: 1,
    padding: [10, 12],
    textStyle: {
      color: tokens.tooltipText,
      fontSize: 12,
    },
    extraCssText: tokens.isDark
      ? 'box-shadow: 0 10px 28px rgba(0, 0, 0, 0.45); border-radius: 8px;'
      : 'box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12); border-radius: 8px;',
    ...extra,
  };
}

export function escapeHtml(raw: unknown): string {
  const str = raw === null || raw === undefined ? '' : String(raw);
  return str
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function buildTooltipRowHtml(
  label: string,
  value: string,
  markerHtml = '',
  valueColor?: string,
): string {
  const colorStyle = valueColor ? `color:${valueColor};` : '';
  return `<div style="display:flex;align-items:center;justify-content:space-between;gap:16px;margin-top:4px;line-height:1.45;">
    <span style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;">${markerHtml}<span>${escapeHtml(label)}</span></span>
    <span style="font-variant-numeric:tabular-nums;font-feature-settings:'tnum';font-weight:600;text-align:right;white-space:nowrap;${colorStyle}">${escapeHtml(value)}</span>
  </div>`;
}

export function buildTooltipWrapperHtml(
  header: string,
  bodyHtml: string,
  tokens: ChartThemeTokens,
  footerHtml = '',
): string {
  return `<div style="min-width:210px;max-width:360px;">
    <div style="font-weight:700;font-size:12px;margin-bottom:6px;color:${tokens.textPrimary};font-variant-numeric:tabular-nums;font-feature-settings:'tnum';">${escapeHtml(header)}</div>
    ${bodyHtml}
    ${footerHtml ? `<div style="margin-top:8px;padding-top:6px;border-top:1px solid ${tokens.gridLineColor};">${footerHtml}</div>` : ''}
  </div>`;
}

export type MetricFormatKind = 'currency' | 'percent' | 'decimal' | 'number';

export function getMetricFormatKind(metricKey: string): MetricFormatKind {
  switch (metricKey) {
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'cpc':
    case 'store_total_sales':
    case 'organic_sales':
    case 'aov':
    case 'cost_per_order':
    case 'revenue_per_click':
      return 'currency';
    case 'acos':
    case 'tacos':
    case 'ctr':
    case 'cvr':
    case 'impression_to_order_rate':
      return 'percent';
    case 'roas':
    case 'units_per_order':
      return 'decimal';
    case 'impressions':
    case 'clicks':
    case 'orders':
    case 'units':
    default:
      return 'number';
  }
}

export function getMetricDecimals(metricKey: string): number {
  switch (metricKey) {
    case 'cpc':
    case 'roas':
    case 'units_per_order':
    case 'cost_per_order':
    case 'revenue_per_click':
      return metricKey === 'roas' ? 2 : 2;
    case 'spend':
    case 'sales':
    case 'advertised_sales':
    case 'other_sales':
    case 'acos':
    case 'tacos':
    case 'ctr':
    case 'cvr':
    case 'aov':
      return 2;
    case 'impression_to_order_rate':
      return 2;
    case 'impressions':
    case 'clicks':
    case 'orders':
    case 'units':
    default:
      return 0;
  }
}

export function formatChartMetricValue(
  value: string | number | null | undefined,
  metricKey: string,
  currency = 'USD',
): string {
  if (value === null || value === undefined || value === '') {
    return '--';
  }
  const kind = getMetricFormatKind(metricKey);
  switch (kind) {
    case 'currency': {
      const decimals = metricKey === 'cpc' ? 4 : 2;
      return formatCurrency(value, currency, decimals);
    }
    case 'percent':
      return formatPercent(value, 2);
    case 'decimal':
      return formatDecimal(value, 2, true);
    case 'number':
    default:
      return formatNumber(value, 0);
  }
}

export function formatAxisTickValue(
  value: number,
  metricKey: string,
  currency = 'USD',
): string {
  if (!Number.isFinite(value)) {
    return '--';
  }
  const kind = getMetricFormatKind(metricKey);
  const abs = Math.abs(value);

  if (kind === 'percent') {
    return `${value.toFixed(abs < 10 && abs > 0 ? 1 : 0)}%`;
  }

  const compact =
    abs >= 1_000_000
      ? `${(value / 1_000_000).toFixed(1)}M`
      : abs >= 10_000
        ? `${(value / 1_000).toFixed(1)}K`
        : abs >= 1_000
          ? `${(value / 1_000).toFixed(1)}K`
          : kind === 'decimal'
            ? value.toFixed(2)
            : metricKey === 'cpc'
              ? value.toFixed(2)
              : String(Math.round(value));

  if (kind === 'currency') {
    const symbol = getCurrencySymbol(currency);
    return value < 0 ? `-${symbol}${compact.replace('-', '')}` : `${symbol}${compact}`;
  }

  return compact;
}

export function toPlotNumber(value: string | number | null | undefined): number {
  if (value === null || value === undefined || value === '') {
    return 0;
  }
  const num = typeof value === 'number' ? value : Number(String(value).replace(/,/g, '').trim());
  return Number.isFinite(num) ? num : 0;
}
