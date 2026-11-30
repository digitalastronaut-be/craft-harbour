import {
	CHART_FONT_FAMILY,
	CHART_FONT_SIZE,
	HEATMAP_CELL_SIZE,
	HEATMAP_ROW_CELLS_HEIGHT,
	HEATMAP_ROW_HEIGHT,
	HEATMAP_ROW_TOP,
	cpColor,
	cssColorToRgb,
	echarts,
	formatShortDate,
	heatmapYearChunks,
	mixRgb,
	observeResize,
	readJsonAttr,
	rgbToHex,
	showChartError,
} from "./shared.js";

function renderOccurrenceChart(el) {
	const dates = readJsonAttr(el, "data-dates", []);
	const counts = readJsonAttr(el, "data-counts", []);
	const seriesLabel = el.getAttribute("data-series-label") || "";

	const hairlineColor = cpColor("--hairline-color");

	const chart = echarts.init(el);

	chart.setOption({
		animation: false,
		grid: { left: 8, right: 8, top: 16, bottom: 8 },
		tooltip: {
			trigger: "axis",
			axisPointer: { type: "none" },
			backgroundColor: "var(--white)",
			borderColor: "var(--medium-hairline-color)",
			borderWidth: 1,
			textStyle: {
				color: "var(--text-color)",
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
			},
			extraCssText: "box-shadow: 0 2px 12px rgb(0 0 0 / 12%); border-radius: 6px;",
			formatter: (params) => `<b>${params[0].axisValueLabel}</b><br>${seriesLabel}: ${params[0].value}`,
		},
		xAxis: {
			type: "category",
			data: dates,
			axisLine: { lineStyle: { color: hairlineColor } },
			axisTick: { show: false },
			axisLabel: { show: false },
		},
		yAxis: {
			type: "value",
			minInterval: 1,
			show: false,
		},
		series: [
			{
				name: seriesLabel,
				type: "bar",
				data: counts,
				barMaxWidth: 24,
				barMinHeight: 3,
				barCategoryGap: "3px",
				itemStyle: { color: "#0594D1", borderRadius: [2, 2, 0, 0] },
			},
		],
	});

	window.addEventListener("resize", () => chart.resize());
}

/**
 * @param {HTMLElement} el
 */
function renderOccurrenceMiniChart(el) {
	const dates = readJsonAttr(el, "data-dates", []);
	const counts = readJsonAttr(el, "data-counts", []);

	const inkColor = cpColor("--medium-text-color");
	const hairlineColor = cpColor("--hairline-color");

	const chart = echarts.init(el);

	chart.setOption({
		animation: false,
		grid: { left: 0, right: 0, top: 18, bottom: 1 },
		tooltip: {
			trigger: "axis",
			axisPointer: { type: "shadow" },
			backgroundColor: "var(--white)",
			borderColor: "var(--medium-hairline-color)",
			borderWidth: 1,
			textStyle: {
				color: "var(--text-color)",
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
			},
			extraCssText: "box-shadow: 0 2px 12px rgb(0 0 0 / 12%); border-radius: 6px;",
			formatter: (params) => {
				const day = formatShortDate(params[0].name);

				return `<b>${day}</b><br>${params[0].value} ${params[0].value === 1 ? "event" : "events"}`;
			},
		},
		xAxis: {
			type: "category",
			data: dates,
			axisLine: { lineStyle: { color: hairlineColor } },
			axisTick: { show: false },
			axisLabel: { show: false },
		},
		yAxis: { type: "value", minInterval: 1, show: false },
		series: [
			{
				type: "bar",
				data: counts,
				barMinHeight: 1,
				barCategoryGap: "2px",
				itemStyle: { color: "#0594D1", borderRadius: [2, 2, 0, 0] },
				markLine: {
					silent: true,
					symbol: "none",
					animation: false,
					data: [{ type: "max" }],
					lineStyle: { color: hairlineColor, type: "dashed", width: 1 },
					label: {
						formatter: "{c}",
						position: "insideEndTop",
						color: inkColor,
						fontFamily: CHART_FONT_FAMILY,
						fontSize: CHART_FONT_SIZE,
					},
				},
			},
		],
	});

	observeResize(el, chart);
}

/**
 * Severity bands for the incidents heatmap — unlike the response-time
 * heatmap's fixed ms thresholds, incident volume has no universal
 * "bad" count: a monitor with a quiet history and one with a noisy one
 * need different scales. Bands are relative to the worst day *within
 * this monitor's own range* instead (see `incidentHeatmapColor()`).
 */
const INCIDENT_BANDS = ["#F2C40C", "#E8730A", "#D1340B"];

function incidentHeatmapColor(count, maxCount, emptyColor) {
	if (count <= 0) return emptyColor;

	const ratio = maxCount > 0 ? count / maxCount : 1;
	const band = ratio > 2 / 3 ? 2 : ratio > 1 / 3 ? 1 : 0;

	return INCIDENT_BANDS[band];
}

function updateIncidentsHeatmapChart(chart, days, maxCount) {
	if (days.length === 0) {
		showChartError(chart, "No occurrence data yet");
		return;
	}

	const inkColor = cpColor("--medium-text-color");
	const backgroundRgb = cssColorToRgb(cpColor("--white"));
	const hairlineRgb = cssColorToRgb(cpColor("--hairline-color"), cpColor("--white"));
	// Zero incidents that day is a real, good value here (unlike the
	// response-time heatmap's "no data"), but reusing that same muted
	// mix still reads as "nothing to report" rather than drawing the eye.
	const emptyColor = rgbToHex(mixRgb(hairlineRgb, backgroundRgb, 0.35));

	const chunks = heatmapYearChunks(days[0].date, days[days.length - 1].date);

	chart.getDom().style.height = `${chunks.length * HEATMAP_ROW_HEIGHT}px`;

	chart.setOption(
		{
			animation: false,
			tooltip: {
				backgroundColor: "var(--white)",
				borderColor: "var(--medium-hairline-color)",
				borderWidth: 1,
				textStyle: {
					color: "var(--text-color)",
					fontFamily: CHART_FONT_FAMILY,
					fontSize: CHART_FONT_SIZE,
				},
				extraCssText: "box-shadow: 0 2px 12px rgb(0 0 0 / 12%); border-radius: 6px;",
				formatter: (params) => {
					const [date, count] = params.value;
					const day = formatShortDate(date);

					if (count <= 0) return `<b>${day}</b><br>No incidents`;

					const breakdown = (params.data.topExceptions || [])
						.map((item) => `${item.exceptionClass}: ${item.count}`)
						.join("<br>");

					return `<b>${day}</b><br>${count} occurrence${count === 1 ? "" : "s"}${breakdown ? `<br><br>${breakdown}` : ""}`;
				},
			},
			calendar: chunks.map(([chunkStart, chunkEnd], index) => ({
				top: HEATMAP_ROW_TOP + index * HEATMAP_ROW_HEIGHT,
				left: 8,
				right: 8,
				height: HEATMAP_ROW_CELLS_HEIGHT,
				cellSize: [HEATMAP_CELL_SIZE, HEATMAP_CELL_SIZE],
				range: [chunkStart, chunkEnd],
				splitLine: { show: false },
				itemStyle: { borderWidth: 0 },
				yearLabel: {
					show: true,
					color: inkColor,
					fontFamily: CHART_FONT_FAMILY,
					fontSize: CHART_FONT_SIZE,
				},
				monthLabel: {
					color: inkColor,
					fontFamily: CHART_FONT_FAMILY,
					fontSize: CHART_FONT_SIZE,
					nameMap: "en",
				},
				dayLabel:
					index === 0
						? {
								color: inkColor,
								fontFamily: CHART_FONT_FAMILY,
								fontSize: CHART_FONT_SIZE,
								nameMap: "en",
								firstDay: 1,
							}
						: { show: false },
			})),
			series: chunks.map(([chunkStart, chunkEnd], index) => ({
				type: "heatmap",
				coordinateSystem: "calendar",
				calendarIndex: index,
				itemStyle: {
					borderColor: cpColor("--white"),
					borderWidth: 3,
					borderRadius: 5,
				},
				data: days
					.filter((day) => day.date >= chunkStart && day.date <= chunkEnd)
					.map((day) => ({
						value: [day.date, day.count],
						topExceptions: day.topExceptions,
						itemStyle: {
							color: incidentHeatmapColor(day.count, maxCount, emptyColor),
						},
					})),
			})),
		},
		{ notMerge: true },
	);

	chart.resize();
}

export function initIncidentsField(fieldEl) {
	const elementId = fieldEl.getAttribute("data-element-id");
	const heatmapChartEl = fieldEl.querySelector("[data-incidents-heatmap-chart]");
	const tableConfigEl = fieldEl.querySelector("[data-incidents-table-config]");

	if (!elementId || !heatmapChartEl) return;

	const heatmapChart = echarts.init(heatmapChartEl);
	observeResize(heatmapChartEl, heatmapChart);

	// Mutable range state `onQueryParams` below reads on *every* request
	// the table makes — initial mount, search, page change, a manual
	// reload — not just once at construction time. `load()` updates this
	// and calls `adminTable.reload()` whenever the date-range picker
	// fires, so the table's own fetches stay scoped to the picked range
	// too, not just the heatmap/stat tiles.
	let currentRange = { dateRange: "thisYear", startDate: null, endDate: null };

	const tableConfig = tableConfigEl ? readJsonAttr(tableConfigEl, "data-incidents-table-config", null) : null;

	const adminTable = tableConfig
		? new Craft.VueAdminTable(
				Object.assign({}, tableConfig, {
					onQueryParams: (params) => {
						params.dateRange = currentRange.dateRange;
						if (currentRange.startDate) params.startDate = currentRange.startDate;
						if (currentRange.endDate) params.endDate = currentRange.endDate;
						return params;
					},
				}),
			)
		: null;

	function load(dateRange, startDate, endDate) {
		currentRange = { dateRange, startDate, endDate };
		if (adminTable) adminTable.reload();

		heatmapChart.showLoading();

		const params = { elementId, dateRange };
		if (startDate) params.startDate = startDate;
		if (endDate) params.endDate = endDate;

		fetch(Craft.getActionUrl("harbour/monitors/incidents-heatmap", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				heatmapChart.hideLoading();
				updateIncidentsHeatmapChart(heatmapChart, body.days || [], body.maxCount || 0);
			})
			.catch(() => {
				heatmapChart.hideLoading();
				showChartError(heatmapChart, "Couldn’t load incident data");
			});
	}

	fieldEl.addEventListener("harbour:dateRangeChange", (event) => {
		load(event.detail.dateRange, event.detail.startDate, event.detail.endDate);
	});

	load("thisYear", null, null);

	// `Craft.VueAdminTable`'s own rows (and their "Trend" cells, see
	// `MonitorsController::occurrenceTrendHtml()`) render into this same
	// `fieldEl` asynchronously, and get torn down and rebuilt wholesale on
	// every search, page change, and reload — this catches each batch as
	// it's added rather than needing a hook into the table's own
	// lifecycle.
	new MutationObserver((mutations) => {
		for (const mutation of mutations) {
			for (const node of mutation.addedNodes) {
				if (node.nodeType !== Node.ELEMENT_NODE) continue;

				if (node.matches("[data-occurrence-mini-chart]")) renderOccurrenceMiniChart(node);
				node.querySelectorAll("[data-occurrence-mini-chart]").forEach(renderOccurrenceMiniChart);
			}
		}
	}).observe(fieldEl, { childList: true, subtree: true });
}

export { renderOccurrenceChart };
