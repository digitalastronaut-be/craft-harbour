import { CHART_FONT_FAMILY, CHART_FONT_SIZE, bucketStartMs, cpColor, echarts, formatAxisDay, observeResize, showChartError } from "./shared.js";

/**
 * Fixed color for every dot on the Maintenance chart — the same blue
 * every other chart's primary series already uses.
 */
const MAINTENANCE_DOT_COLOR = "#0594D1";

/**
 * Display labels for the Maintenance chart's categories — also doubles
 * as `yAxis.data`'s bottom-to-top row order (see `initMaintenanceField()`),
 * so Composer/Npm/Platform/Application each get their own lane instead
 * of every category's dots stacking on one shared row. `npm` is spelled
 * "Npm" here rather than its usual all-lowercase branding, to match the
 * title-case of the other three row labels. The raw `software` key (see
 * `MaintenanceEventsService::recordBatch()` on the Bouy side) is labeled
 * "Application" here since it covers Craft
 * core *and* plugin updates, not literally "software" in some broader
 * sense the other three rows don't already cover too.
 */
const MAINTENANCE_CATEGORY_LABELS = {
	platform: "Platform",
	npm: "Npm",
	composer: "Composer",
	software: "Application",
};

const MAINTENANCE_CATEGORY_ORDER = Object.keys(MAINTENANCE_CATEGORY_LABELS);

const MAINTENANCE_DOT_MIN_SIZE = 8;
const MAINTENANCE_DOT_MAX_SIZE = 36;

/**
 * How fast dot size grows with `point.percent` — see `maintenanceDotSize()`.
 * Tuned against `MonitorsController::MAINTENANCE_BUMP_WEIGHTS_PERCENT` so a
 * single plugin patch (1%) reads as a small, easy-to-miss dot, a solo
 * Craft major upgrade (25%) reads as clearly the biggest *routine* event,
 * and only an unusually large batch of simultaneous major bumps pushes
 * past that up to the hard cap.
 */
const MAINTENANCE_DOT_SCALE = 4;

/**
 * Pure `point.percent` → dot size — size reflects *how big* the update(s)
 * were (`MonitorsController::versionBumpPercent()`'s weighted percentage,
 * summed across every component in this point), not how many packages
 * happened to change at once; a single Craft major release should read
 * as a bigger event than ten unrelated patch bumps, which a naive
 * "bigger batch = bigger dot" rule would get backwards. Square-rooted
 * rather than linear so the scale doesn't blow up once several sizable
 * bumps land in the same batch — a 4x bigger percentage reads as a 2x
 * bigger radius, not 4x.
 *
 * @param {{percent: number}} point
 */
function maintenanceDotSize(point) {
	const size = MAINTENANCE_DOT_MIN_SIZE + Math.sqrt(point.percent) * MAINTENANCE_DOT_SCALE;

	return Math.max(MAINTENANCE_DOT_MIN_SIZE, Math.min(MAINTENANCE_DOT_MAX_SIZE, size));
}

/**
 * @param {{category: string, components: Array<{name: string, oldVersion: string, newVersion: string}>}} point
 */
function maintenanceTooltip(point) {
	const lines = point.components.map((c) => `${c.name}: ${c.oldVersion} → ${c.newVersion}`).join("<br>");

	return `<b>${MAINTENANCE_CATEGORY_LABELS[point.category] || point.category}</b><br>${lines}`;
}

export function initMaintenanceField(fieldEl) {
	const elementId = fieldEl.getAttribute("data-element-id");
	const chartEl = fieldEl.querySelector("[data-maintenance-chart]");

	if (!elementId || !chartEl) return;

	const hairlineColor = cpColor("--hairline-color");
	const inkColor = cpColor("--medium-text-color");

	const chart = echarts.init(chartEl);

	chart.setOption({
		animation: false,
		// `containLabel: true` so the y-axis row labels (the longest,
		// "Platform"/"Composer", is wider than this chart used when every
		// category shared one hidden lane) get room without needing a
		// hand-tuned `left` pixel value that would drift if a label changes.
		grid: { left: 8, right: 8, top: 16, bottom: 28, containLabel: true },
		tooltip: {
			trigger: "item",
			backgroundColor: "var(--white)",
			borderColor: "var(--medium-hairline-color)",
			borderWidth: 1,
			textStyle: {
				color: "var(--text-color)",
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
			},
			extraCssText: "box-shadow: 0 2px 12px rgb(0 0 0 / 12%); border-radius: 6px;",
			formatter: (params) => maintenanceTooltip(params.data.point),
		},
		// Same tick formatting as the Performance tab's response-time
		// chart (`emptyResponseTimeChartOption()`) — `hideOverlap` plus a
		// `formatAxisDay` formatter reads far more cleanly than echarts'
		// own default time-axis labels. Always day-formatted here, never
		// `formatAxisTime`: unlike that chart (which switches on bucket
		// resolution), every point on this one is a whole day's batch,
		// so there's no intraday case to format for.
		xAxis: {
			type: "time",
			axisLine: { lineStyle: { color: hairlineColor } },
			axisTick: { show: false },
			axisLabel: {
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				hideOverlap: true,
				formatter: formatAxisDay,
			},
		},
		// One row per category (`MAINTENANCE_CATEGORY_ORDER`, bottom to
		// top) rather than every dot sharing a single hidden lane — a
		// Composer and an Npm bump detected on the same day (as happens
		// most of the time, since both run in the same dependency-audit
		// cron) now land on two different rows instead of one dot hiding
		// the other.
		yAxis: {
			type: "category",
			data: MAINTENANCE_CATEGORY_ORDER.map((category) => MAINTENANCE_CATEGORY_LABELS[category]),
			// No boundary gap — without it, a category's tick (and so its
			// `splitLine` below) sits at the *center* of its band, same
			// place `MAINTENANCE_CATEGORY_ORDER.indexOf(...)` plots that
			// category's own dots, so each lane gets a guide line running
			// straight through its dots rather than one at the boundary
			// between lanes.
			boundaryGap: false,
			axisLine: { show: false },
			axisTick: { show: false },
			splitLine: {
				show: true,
				lineStyle: { color: hairlineColor, type: "dotted" },
			},
			// `interval: 0` forces every row's label to render — there are
			// only ever these 4 fixed categories, so (given the chart's own
			// height, sized for exactly this) there's no real overlap risk
			// echarts' own "auto" skipping needs to guard against, and that
			// default was dropping labels here. `margin` is bumped past
			// echarts' own default (8px) so labels don't sit flush against
			// the chart's leftmost dots.
			axisLabel: {
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				interval: 0,
				margin: 16,
			},
		},
		series: [{ type: "scatter", data: [] }],
	});

	observeResize(chartEl, chart);

	function load(dateRange, startDate, endDate) {
		chart.showLoading();

		const params = { elementId, dateRange };
		if (startDate) params.startDate = startDate;
		if (endDate) params.endDate = endDate;

		fetch(Craft.getActionUrl("harbour/monitors/maintenance-events", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				chart.hideLoading();

				const data = (body.points || []).map((point) => ({
					value: [bucketStartMs(point.date), MAINTENANCE_CATEGORY_ORDER.indexOf(point.category)],
					point,
					symbolSize: maintenanceDotSize(point),
					itemStyle: {
						color: MAINTENANCE_DOT_COLOR,
					},
				}));

				chart.setOption({ series: [{ data }] });
			})
			.catch(() => {
				chart.hideLoading();
				showChartError(chart, "Couldn’t load maintenance data");
			});
	}

	// Listens on `document`, not `fieldEl` — unlike every other chart
	// field's picker, this one is rendered into the page's own
	// action-button slot rather than inside `fieldEl` itself (see
	// `MonitorSoftwareField::maintenanceRangePickerHtml()`'s own
	// docblock), so the event (dispatched with `bubbles: true` in
	// `_dateRangeField.twig`) never reaches `fieldEl` by bubbling through
	// it — it lives in a separate branch of the DOM entirely. Safe to
	// listen this broadly only because at most one Maintenance field
	// (and so at most one such picker) exists per page.
	document.addEventListener("harbour:dateRangeChange", (event) => {
		load(event.detail.dateRange, event.detail.startDate, event.detail.endDate);
	});

	load("thisYear", null, null);
}
