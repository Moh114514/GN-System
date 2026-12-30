import * as echarts from 'echarts';

const pageNavigationStorageScope = document.body?.dataset.pageNavigationScope || 'guest';
const pageNavigationStoragePrefix = `gn-page-navigation:${pageNavigationStorageScope}:`;

if ('scrollRestoration' in window.history) {
    window.history.scrollRestoration = 'manual';
}

function pageNavigationStorageKey(type, url) {
    return `${pageNavigationStoragePrefix}${type}:${encodeURIComponent(url)}`;
}

function resolvePageNavigationUrl(value) {
    if (! value) {
        return null;
    }

    try {
        return new URL(value instanceof URL ? value.href : value, window.location.href);
    } catch {
        return null;
    }
}

function savePageScrollPosition(url = window.location.href) {
    try {
        sessionStorage.setItem(
            pageNavigationStorageKey('scroll', url),
            JSON.stringify({ top: window.scrollY }),
        );
    } catch {
        // Storage can be unavailable in private browsing; navigation still works normally.
    }
}

function readPageScrollPosition(url = window.location.href) {
    try {
        const value = JSON.parse(sessionStorage.getItem(pageNavigationStorageKey('scroll', url)) || 'null');

        return Number.isFinite(value?.top) ? value.top : null;
    } catch {
        return null;
    }
}

function savePageReturnContext(targetUrl) {
    try {
        const storageKey = pageNavigationStorageKey('return', targetUrl);
        const existing = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
        const contexts = Array.isArray(existing) ? existing : (existing ? [existing] : []);
        const next = [window.location.href, ...contexts.filter((url) => url !== window.location.href)].slice(0, 8);

        sessionStorage.setItem(
            storageKey,
            JSON.stringify(next),
        );
    } catch {
        // Storage can be unavailable in private browsing; the explicit route remains available.
    }
}

function clearPageReturnContext(url = window.location.href) {
    try {
        sessionStorage.removeItem(pageNavigationStorageKey('return', url));
    } catch {
        // Storage can be unavailable in private browsing; the explicit route remains available.
    }
}

function syncDirectPageReturnContext() {
    const navigationEntry = performance.getEntriesByType?.('navigation')?.[0];
    if (navigationEntry?.type !== 'navigate') {
        return;
    }

    if (! document.referrer) {
        clearPageReturnContext();
        return;
    }

    const referrer = resolvePageNavigationUrl(document.referrer);
    if (! referrer || referrer.origin !== window.location.origin) {
        clearPageReturnContext();
        return;
    }

    try {
        const storageKey = pageNavigationStorageKey('return', window.location.href);
        const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
        const contexts = Array.isArray(stored) ? stored : (stored ? [stored] : []);
        const isChildReferrer = referrer.pathname.startsWith(`${window.location.pathname}/`);

        if (! isChildReferrer && ! contexts.includes(referrer.href)) {
            clearPageReturnContext();
        }
    } catch {
        // Storage can be unavailable in private browsing; the explicit route remains available.
    }
}

const drillDownSourcePrefixes = [
    '/reports/institution-sales',
    '/team-overview',
    '/direct-team-overview',
    '/search',
];

const drillDownTargetPrefixes = [
    '/orders/',
    '/customers/',
    '/direct-customers/',
];

function isWhitelistedDrillDown(sourcePathname, targetPathname) {
    if (! drillDownTargetPrefixes.some((prefix) => targetPathname.startsWith(prefix))) {
        return false;
    }

    return drillDownSourcePrefixes.some(
        (prefix) => sourcePathname === prefix || sourcePathname.startsWith(`${prefix}/`),
    );
}

function applyPageReturnContext() {
    const pageBack = document.querySelector('[data-page-back]');
    const fallbackPath = pageBack?.dataset.pageBackPath;

    if (! pageBack || ! fallbackPath) {
        return;
    }

    try {
        const storageKey = pageNavigationStorageKey('return', window.location.href);
        const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
        const contexts = Array.isArray(stored) ? stored : (stored ? [stored] : []);
        const sourceIndex = contexts.findIndex((url) => {
            const source = resolvePageNavigationUrl(url);

            if (source?.origin !== window.location.origin) {
                return false;
            }

            return source.pathname === fallbackPath
                || isWhitelistedDrillDown(source.pathname, window.location.pathname);
        });
        const source = resolvePageNavigationUrl(contexts[sourceIndex]);

        if (! source || sourceIndex < 0) {
            return;
        }

        pageBack.setAttribute('href', source.href);
        const labelEl = pageBack.querySelector('[data-page-back-label]');
        const drilldownLabel = pageBack.dataset.pageBackDrilldownLabel;
        if (source.pathname !== fallbackPath && labelEl && drilldownLabel) {
            labelEl.textContent = drilldownLabel;
        }
        // Keep the source stack so an intermediate edit page can return to this
        // detail page without losing the original list filters and scroll state.
    } catch {
        // Storage can be unavailable in private browsing; the explicit route remains available.
    }
}

let pageNavigationVersion = 0;

function restorePageScrollPosition(navigationVersion) {
    const top = readPageScrollPosition();

    if (top === null) {
        return;
    }

    let attempts = 0;
    const restore = () => {
        if (navigationVersion !== pageNavigationVersion) {
            return;
        }

        const documentHeight = Math.max(
            document.documentElement?.scrollHeight || 0,
            document.body?.scrollHeight || 0,
        );
        const maxScrollTop = Math.max(0, documentHeight - window.innerHeight);

        // Livewire can finish replacing the page after `livewire:navigated`.
        // Wait until the new layout is tall enough, otherwise scrollTo clamps
        // the requested position to zero and the list stays at the top.
        if (maxScrollTop < top && attempts < 40) {
            attempts += 1;
            window.setTimeout(restore, 100);
            return;
        }

        window.scrollTo({ top, left: 0, behavior: 'auto' });
    };

    window.requestAnimationFrame(() => window.requestAnimationFrame(restore));
}

let pageScrollSaveTimer = null;

window.addEventListener('scroll', () => {
    if (pageScrollSaveTimer !== null) {
        return;
    }

    pageScrollSaveTimer = window.setTimeout(() => {
        pageScrollSaveTimer = null;
        savePageScrollPosition();
    }, 100);
}, { passive: true });

window.addEventListener('pagehide', () => savePageScrollPosition());

document.addEventListener('livewire:navigate', (event) => {
    const target = resolvePageNavigationUrl(event.detail?.url);

    savePageScrollPosition();
    if (target && target.origin === window.location.origin) {
        savePageReturnContext(target.href);
    }
});

document.addEventListener('livewire:navigated', () => {
    pageNavigationVersion += 1;
    applyPageReturnContext();
    restorePageScrollPosition(pageNavigationVersion);
});

if (typeof window.__gnStartAlpine === 'function') {
    const startAlpine = window.__gnStartAlpine;
    delete window.__gnStartAlpine;
    startAlpine();
}

const chartInstances = new WeakMap();
const chartObservers = new WeakMap();

function dashboardColors(element) {
    const styles = window.getComputedStyle(element);
    const rootStyles = window.getComputedStyle(document.documentElement);

    return {
        primary: rootStyles.getPropertyValue('--crm-primary').trim() || '#14b8a6',
        blue: rootStyles.getPropertyValue('--crm-blue').trim() || '#3b82f6',
        ink: rootStyles.getPropertyValue('--crm-ink').trim() || '#1f2937',
        muted: rootStyles.getPropertyValue('--crm-muted').trim() || '#6b7280',
        line: rootStyles.getPropertyValue('--crm-line').trim() || '#e5e7eb',
        surface: styles.backgroundColor,
    };
}

function renderDashboardCharts() {
    document.querySelectorAll('[data-dashboard-chart]').forEach((element) => {
        const values = JSON.parse(element.dataset.chartValues || '[]');
        const key = element.dataset.dashboardChart;
        const colors = dashboardColors(element);
        const existingChart = chartInstances.get(element);
        if (values.length === 0) {
            existingChart?.clear();
            return;
        }
        const chart = existingChart ?? echarts.init(element);
        if (!existingChart) {
            chartInstances.set(element, chart);
        }
        const categories = values.map((row) => row.key);
        const data = values.map((row) => row.value);
        const isPie = ['grade_distribution', 'source_distribution'].includes(key);
        const isLine = ['monthly_promotion', 'monthly_consumption'].includes(key);
        const isRate = ['repurchase_rate', 'followup_completion_rate'].includes(key);
        const isRevenueOrders = key === 'monthly_revenue_orders';
        let seriesLabels = ['', ''];
        if (isRevenueOrders && element.dataset.seriesLabels) {
            try {
                const parsedLabels = JSON.parse(element.dataset.seriesLabels);
                if (Array.isArray(parsedLabels) && parsedLabels.length >= 2) {
                    seriesLabels = [
                        String(parsedLabels[0] || seriesLabels[0]),
                        String(parsedLabels[1] || seriesLabels[1]),
                    ];
                }
            } catch {
                // Keep fallback labels if dataset JSON is malformed.
            }
        }
        const palette = [colors.primary, colors.blue, '#8b5cf6', '#f59e0b', '#10b981', '#ef4444'];
        const option = isRevenueOrders ? {
            tooltip: { trigger: 'axis' },
            grid: { left: 68, right: 48, top: 22, bottom: 42 },
            xAxis: {
                type: 'category',
                data: categories,
                axisLine: { lineStyle: { color: colors.line } },
                axisLabel: { color: colors.muted },
            },
            yAxis: [{
                type: 'value',
                splitLine: { lineStyle: { color: colors.line, type: 'dashed' } },
                axisLabel: {
                    color: colors.muted,
                    formatter: (value) => Number(value).toLocaleString(),
                },
            }, {
                type: 'value',
                splitLine: { show: false },
                axisLabel: { color: colors.muted },
                minInterval: 1,
            }],
            series: [{
                name: seriesLabels[0],
                type: 'bar',
                data,
                barMaxWidth: 34,
                itemStyle: { color: colors.primary, borderRadius: [5, 5, 0, 0] },
            }, {
                name: seriesLabels[1],
                type: 'line',
                yAxisIndex: 1,
                data: values.map((row) => row.orders),
                smooth: true,
                symbolSize: 7,
                itemStyle: { color: colors.blue },
                lineStyle: { width: 3, color: colors.blue },
            }],
        } : isPie ? {
            color: palette,
            tooltip: { trigger: 'item', valueFormatter: (value) => Number(value).toLocaleString() },
            legend: { bottom: 0, textStyle: { color: colors.muted } },
            series: [{
                type: 'pie',
                radius: ['42%', '70%'],
                center: ['50%', '44%'],
                label: { color: colors.ink, formatter: '{b}\n{d}%' },
                data: values.map((row) => ({ name: row.key, value: row.value })),
            }],
        } : isRate ? {
            series: [{
                type: 'gauge',
                startAngle: 210,
                endAngle: -30,
                min: 0,
                max: 100,
                progress: { show: true, width: 14, itemStyle: { color: colors.primary } },
                axisLine: { lineStyle: { width: 14, color: [[1, colors.line]] } },
                pointer: { show: false },
                axisTick: { show: false },
                splitLine: { show: false },
                axisLabel: { show: false },
                detail: {
                    valueAnimation: true,
                    formatter: '{value}%',
                    color: colors.ink,
                    fontSize: 28,
                    offsetCenter: [0, '8%'],
                },
                data: [{ value: Number(Number(data[0] || 0).toFixed(2)) }],
            }],
        } : {
            tooltip: { trigger: 'axis' },
            grid: { left: 58, right: 18, top: 20, bottom: 48 },
            xAxis: {
                type: 'category',
                data: categories,
                axisLine: { lineStyle: { color: colors.line } },
                axisLabel: { color: colors.muted, interval: 0, rotate: categories.length > 5 ? 25 : 0 },
            },
            yAxis: {
                type: 'value',
                splitLine: { lineStyle: { color: colors.line, type: 'dashed' } },
                axisLabel: { color: colors.muted },
            },
            series: [{
                type: isLine ? 'line' : 'bar',
                data,
                smooth: isLine,
                symbolSize: 7,
                barMaxWidth: 34,
                itemStyle: { color: colors.primary, borderRadius: isLine ? 0 : [5, 5, 0, 0] },
                lineStyle: { width: 3, color: colors.primary },
                areaStyle: isLine ? { color: 'rgba(20, 184, 166, 0.14)' } : undefined,
            }],
        };
        chart.setOption({
            animation: true,
            animationDuration: 650,
            animationDurationUpdate: 850,
            animationEasing: 'cubicOut',
            animationEasingUpdate: 'cubicInOut',
            ...option,
        }, { notMerge: true, lazyUpdate: false });
        if (!chartObservers.has(element)) {
            const observer = new ResizeObserver(() => chart.resize());
            observer.observe(element);
            chartObservers.set(element, observer);
        }
    });
}

function scheduleDashboardCharts() {
    window.requestAnimationFrame(() => window.requestAnimationFrame(renderDashboardCharts));
}

let activeBusinessAlertKeys = new Set();

function businessAlertKey(element) {
    return element.dataset.businessAlertKey || element.id;
}

function focusBusinessAlert(element) {
    if (!element) {
        return;
    }
    const rect = element.getBoundingClientRect();
    const inViewport = rect.top >= 0 && rect.bottom <= window.innerHeight;
    if (inViewport) {
        return;
    }
    const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    element.scrollIntoView({ behavior, block: 'start' });
    const focusTarget = element.querySelector('button, a, input, textarea, select') || element;
    focusTarget.focus({ preventScroll: true });
}

function syncBusinessAlerts() {
    const elements = [...document.querySelectorAll('[data-business-alert]')];
    const nextKeys = new Set();
    elements.forEach((element) => {
        const key = businessAlertKey(element);
        nextKeys.add(key);
        if (!activeBusinessAlertKeys.has(key)) {
            focusBusinessAlert(element);
        }
    });
    activeBusinessAlertKeys = nextKeys;
}

document.addEventListener('DOMContentLoaded', () => {
    syncDirectPageReturnContext();
    applyPageReturnContext();
    scheduleDashboardCharts();
});
document.addEventListener('dashboard-updated', scheduleDashboardCharts);
document.addEventListener('livewire:navigated', () => {
    activeBusinessAlertKeys = new Set();
    scheduleDashboardCharts();
    syncBusinessAlerts();
});
window.addEventListener('business-alert-focus', (event) => {
    const element = document.getElementById(event.detail?.alertId || '');
    if (element) {
        focusBusinessAlert(element);
        activeBusinessAlertKeys.add(businessAlertKey(element));
    }
});
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morphed', () => {
        scheduleDashboardCharts();
        syncBusinessAlerts();
    });
});
