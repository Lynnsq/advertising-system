<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import * as echarts from 'echarts';
import type { ECElementEvent, ECharts, EChartsOption } from 'echarts';
import { useI18n } from 'vue-i18n';
import { useAppStore } from '@/stores/app';

const props = withDefaults(
  defineProps<{
    option: EChartsOption | null | undefined;
    loading?: boolean;
    empty?: boolean;
    emptyText?: string;
    height?: string | number;
    minHeight?: string | number;
    notMerge?: boolean;
    group?: string;
  }>(),
  {
    loading: false,
    empty: false,
    emptyText: undefined,
    height: '340px',
    minHeight: undefined,
    notMerge: true,
    group: undefined,
  },
);

const emit = defineEmits<{
  chartClick: [params: ECElementEvent];
  chartReady: [instance: ECharts];
}>();

const { t } = useI18n();
const appStore = useAppStore();

const containerRef = ref<HTMLDivElement | null>(null);
let chartInstance: ECharts | null = null;
let resizeObserver: ResizeObserver | null = null;

function resolveDimension(val: string | number | undefined): string | undefined {
  if (val === undefined) {
    return undefined;
  }
  return typeof val === 'number' ? `${val}px` : val;
}

const wrapperStyle = computed(() => ({
  height: resolveDimension(props.height) ?? '340px',
  minHeight: resolveDimension(props.minHeight) ?? resolveDimension(props.height) ?? '240px',
}));

const resolvedEmptyText = computed(() => props.emptyText || t('charts.noData'));

function renderChart(): void {
  if (!chartInstance) {
    return;
  }
  if (props.empty || !props.option) {
    chartInstance.clear();
    return;
  }
  chartInstance.setOption(props.option, { notMerge: props.notMerge });
}

function handleWindowResize(): void {
  chartInstance?.resize();
}

onMounted(() => {
  if (!containerRef.value) {
    return;
  }
  chartInstance = echarts.init(containerRef.value);
  if (props.group) {
    chartInstance.group = props.group;
  }
  chartInstance.on('click', (params: ECElementEvent) => {
    emit('chartClick', params);
  });

  renderChart();
  emit('chartReady', chartInstance);

  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(() => {
      chartInstance?.resize();
    });
    resizeObserver.observe(containerRef.value);
  }
  if (typeof window !== 'undefined') {
    window.addEventListener('resize', handleWindowResize);
  }
});

watch(
  [
    () => props.option,
    () => props.empty,
    () => props.notMerge,
    () => appStore.theme,
    () => appStore.locale,
    () => appStore.timezone,
  ],
  () => {
    renderChart();
  },
  { deep: true },
);

watch(
  () => props.group,
  (nextGroup) => {
    if (chartInstance && nextGroup !== undefined) {
      chartInstance.group = nextGroup;
    }
  },
);

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('resize', handleWindowResize);
  }
  if (resizeObserver) {
    resizeObserver.disconnect();
    resizeObserver = null;
  }
  if (chartInstance) {
    chartInstance.dispose();
    chartInstance = null;
  }
});

defineExpose({
  getInstance: (): ECharts | null => chartInstance,
  resize: (): void => {
    chartInstance?.resize();
  },
});
</script>

<template>
  <div class="base-chart-shell" :style="wrapperStyle">
    <div
      ref="containerRef"
      class="base-chart-canvas"
      :class="{ 'is-dimmed': loading || empty }"
    />

    <div v-if="loading" class="base-chart-overlay is-loading">
      <a-spin :tip="t('charts.loading')" />
    </div>

    <div v-else-if="empty" class="base-chart-overlay is-empty">
      <a-empty :description="resolvedEmptyText" :image-style="{ height: '44px' }" />
    </div>
  </div>
</template>

<style scoped>
.base-chart-shell {
  position: relative;
  width: 100%;
}

.base-chart-canvas {
  width: 100%;
  height: 100%;
  transition: opacity 0.2s ease;
}

.base-chart-canvas.is-dimmed {
  opacity: 0.4;
}

.base-chart-overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}

.base-chart-overlay.is-loading {
  background-color: transparent;
}

.base-chart-overlay.is-empty {
  pointer-events: none;
}
</style>
