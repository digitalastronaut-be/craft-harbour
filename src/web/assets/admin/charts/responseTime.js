import {
	CHART_FONT_FAMILY,
	CHART_FONT_SIZE,
	HEATMAP_CELL_SIZE,
	HEATMAP_ROW_CELLS_HEIGHT,
	HEATMAP_ROW_HEIGHT,
	HEATMAP_ROW_TOP,
	bucketStartMs,
	cpColor,
	cssColorToRgb,
	echarts,
	formatAxisDay,
	formatAxisTime,
	formatDateTime,
	formatShortDate,
	heatmapYearChunks,
	mixRgb,
	observeResize,
	rgbToHex,
	showChartError,
} from "./shared.js";
import { emptyRequestVolumeChartOption, updateRequestVolumeChart } from "./requestVolume.js";

function toIsoDate(date) {
	return date.toISOString().slice(0, 10);
}

function placeholderHeatmapRange() {
	const today = new Date();
	const yearAgo = new Date(today);
	yearAgo.setDate(yearAgo.getDate() - 364);

	return [toIsoDate(yearAgo), toIsoDate(today)];
}

function emptyResponseTimeChartOption() {
	const inkColor = cpColor("--medium-text-color");
	const hairlineColor = cpColor("--hairline-color");

	return {
		animation: false,
		grid: { left: 8, right: 8, top: 16, bottom: 28 },
		tooltip: {
			trigger: "axis",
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
				const byName = Object.fromEntries(params.map((p) => [p.seriesName, p.value[1]]));
				const time = formatDateTime(new Date(params[0].value[0]).toISOString());

				return `<b>${time}</b><br>avg: ${byName.Average}ms &middot; min: ${byName.Min}ms &middot; max: ${byName.Max}ms`;
			},
		},

		xAxis: {
			type: "time",
			axisLine: { lineStyle: { color: hairlineColor } },
			axisTick: { show: false },
			axisLabel: {
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				hideOverlap: true,
			},
		},
		yAxis: {
			type: "value",
			position: "right",
			axisLabel: {
				inside: true,
				verticalAlign: "top",
				padding: [4, 0, 0, 0],
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				formatter: "{value}ms",
				showMinLabel: false,
			},
			splitLine: { lineStyle: { color: hairlineColor, type: "dashed" } },
		},
		series: [
			{
				id: "max",
				name: "Max",
				type: "line",
				data: [],
				symbol: "none",
				smooth: true,
				lineStyle: { color: "#0594D1", width: 1, type: "dashed" },
			},
			{
				id: "min",
				name: "Min",
				type: "line",
				data: [],
				symbol: "none",
				smooth: true,
				lineStyle: { color: "#0594D1", width: 1, type: "dashed" },
			},
			{
				id: "average",
				name: "Average",
				type: "line",
				data: [],
				symbol: "none",
				smooth: true,
				lineStyle: { color: "#0594D1", width: 2 },
				markLine: {
					silent: true,
					symbol: "none",
					animation: false,
					data: responseTimeBandBoundaries().map((boundary, index, boundaries) => ({
						yAxis: boundary.ms,
						lineStyle: { color: boundary.color, type: "dashed", width: 1 },
						label: {
							formatter: () => `${boundary.ms}ms`,
							color: boundary.color,
							backgroundColor: cpColor("--white"),
							padding: [1, 4],
							position: "middle",
							offset: [(index - (boundaries.length - 1) / 2) * RESPONSE_TIME_LABEL_SPACING_PX, 0],
							fontFamily: CHART_FONT_FAMILY,
							fontSize: CHART_FONT_SIZE,
						},
					})),
				},
			},
		],
	};
}

function updateResponseTimeChart(chart, points, resolutionMinutes, selectedStart, selectedEnd) {
	const toSeries = (key) => points.map((point) => [bucketStartMs(point.bucketStart), point[key]]);

	const formatTick = (resolutionMinutes || 0) >= 1440 ? formatAxisDay : formatAxisTime;

	chart.setOption(
		{
			xAxis: {
				min: new Date(selectedStart).getTime(),
				max: new Date(selectedEnd).getTime(),
				axisLabel: { formatter: formatTick },
			},
			series: [
				{ id: "max", data: toSeries("maxMs") },
				{ id: "min", data: toSeries("minMs") },
				{ id: "average", data: toSeries("avgMs") },
			],
		},
		{ notMerge: false },
	);
}

// Navigation Timing API phases, in the order a request actually moves
// through them, each paired with a slot from the validated categorical
// palette (dataviz skill, references/palette.md) in that same fixed
// order — adjacent slots clear the colorblind-separation checks, which
// is exactly what a stack needs.
const RESPONSE_TIME_COMPONENTS = [
	{ key: "dns", label: "DNS lookup", color: "#2a78d6" },
	{ key: "tcp", label: "TCP connect", color: "#eb6834" },
	{ key: "tls", label: "TLS handshake", color: "#1baf7a" },
	{ key: "ttfb", label: "Server response", color: "#eda100" },
	{ key: "download", label: "Content download", color: "#e87ba4" },
	{ key: "domProcessing", label: "DOM processing", color: "#008300" },
];

function emptyResponseTimeComponentsChartOption() {
	const inkColor = cpColor("--medium-text-color");
	const hairlineColor = cpColor("--hairline-color");

	return {
		animation: false,
		grid: { left: 8, right: 8, top: 40, bottom: 28 },
		legend: {
			top: 0,
			left: "center",
			itemWidth: 10,
			itemHeight: 10,
			itemGap: 16,
			icon: "circle",
			textStyle: { color: inkColor, fontFamily: CHART_FONT_FAMILY, fontSize: CHART_FONT_SIZE },
		},
		tooltip: {
			trigger: "axis",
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
				const time = formatDateTime(new Date(params[0].value[0]).toISOString());
				const total = params.reduce((sum, p) => sum + (p.value[1] || 0), 0);
				const rows = params.map((p) => `${p.marker}${p.seriesName}: ${Math.round(p.value[1])}ms`).join("<br>");

				return `<b>${time}</b><br>${rows}<br><b>Total: ${Math.round(total)}ms</b>`;
			},
		},
		xAxis: {
			type: "time",
			axisLine: { lineStyle: { color: hairlineColor } },
			axisTick: { show: false },
			axisLabel: {
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				hideOverlap: true,
			},
		},
		yAxis: {
			type: "value",
			position: "right",
			axisLabel: {
				inside: true,
				verticalAlign: "top",
				padding: [4, 0, 0, 0],
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				formatter: "{value}ms",
				showMinLabel: false,
			},
			splitLine: { lineStyle: { color: hairlineColor, type: "dashed" } },
		},
		series: RESPONSE_TIME_COMPONENTS.map(({ key, label, color }) => ({
			id: key,
			name: label,
			type: "line",
			stack: "components",
			data: [],
			symbol: "none",
			smooth: true,
			lineStyle: { color, width: 2, cap: "round", join: "round" },
			itemStyle: { color },
		})),
	};
}

function updateResponseTimeComponentsChart(chart, points, resolutionMinutes, selectedStart, selectedEnd) {
	const toSeries = (key) => points.map((point) => [bucketStartMs(point.bucketStart), point[key] || 0]);

	const formatTick = (resolutionMinutes || 0) >= 1440 ? formatAxisDay : formatAxisTime;

	chart.setOption(
		{
			xAxis: {
				min: new Date(selectedStart).getTime(),
				max: new Date(selectedEnd).getTime(),
				axisLabel: { formatter: formatTick },
			},
			series: RESPONSE_TIME_COMPONENTS.map(({ key }) => ({ id: key, data: toSeries(key) })),
		},
		{ notMerge: false },
	);
}

const RESPONSE_TIME_BAND_STRIP_HEIGHT = 4;

function emptyResponseTimeDistributionChartOption() {
	const inkColor = cpColor("--medium-text-color");
	const hairlineColor = cpColor("--hairline-color");

	return {
		animation: false,
		grid: [
			{ left: 8, right: 8, top: 16, bottom: 46 },
			{
				left: 8,
				right: 8,
				bottom: 28,
				height: RESPONSE_TIME_BAND_STRIP_HEIGHT,
			},
		],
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
			formatter: (params) => `<b>${params[0].axisValueLabel}</b><br>${params[0].value}% of requests`,
		},
		xAxis: [
			{
				gridIndex: 0,
				type: "category",
				data: [],
				boundaryGap: false,
				axisLine: { lineStyle: { color: hairlineColor } },
				axisTick: { show: false },
				// Labels live on the strip's axis below instead, so the two
				// never show twice.
				axisLabel: { show: false },
			},
			{
				gridIndex: 1,
				type: "category",
				data: [],
				axisLine: { show: false },
				axisTick: { show: false },
				axisPointer: { show: false },
				axisLabel: {
					color: inkColor,
					fontFamily: CHART_FONT_FAMILY,
					fontSize: CHART_FONT_SIZE,
					hideOverlap: true,
				},
			},
		],
		yAxis: [
			{
				gridIndex: 0,
				type: "value",
				position: "right",
				splitNumber: 3,
				axisLabel: {
					inside: true,
					verticalAlign: "top",
					padding: [4, 0, 0, 0],
					color: inkColor,
					fontFamily: CHART_FONT_FAMILY,
					fontSize: CHART_FONT_SIZE,
					formatter: "{value}%",
					showMinLabel: false,
				},
				splitLine: { lineStyle: { color: hairlineColor, type: "dashed" } },
			},
			{
				gridIndex: 1,
				type: "value",
				show: false,
				min: 0,
				max: 1,
				axisPointer: { show: false },
			},
		],
		series: [
			{
				name: "Requests",
				type: "line",
				xAxisIndex: 0,
				yAxisIndex: 0,
				smooth: true,
				data: [],
				symbol: "none",
				lineStyle: { color: "#0594D1", width: 2 },
				areaStyle: { color: "#0594D1", opacity: 0.12 },
				markLine: { silent: true, symbol: "none", data: [] },
			},
			{
				name: "Band",
				type: "bar",
				xAxisIndex: 1,
				yAxisIndex: 1,
				data: [],
				barCategoryGap: "0%",
				barGap: "0%",
				silent: true,
				tooltip: { show: false },
				emphasis: { disabled: true },
			},
		],
	};
}

function updateResponseTimeDistributionChart(chart, distribution) {
	const labels = distribution.labels || [];
	const bandData = (distribution.binStartMs || []).map((ms) => ({
		value: 1,
		itemStyle: { color: responseTimeBandColor(ms) },
	}));

	const percentileMarkers = [
		{ key: "p50", color: "#5A6B7A", position: "insideStartTop" },
		{ key: "p90", color: "#C98A1B", position: "insideMiddleTop" },
		{ key: "p99", color: "#D1340B", position: "insideEndTop" },
	].map(({ key, color, position }) => ({
		ms: distribution[`${key}Ms`] || 0,
		binIndex: distribution[`${key}BinIndex`] || 0,
		label: key.toUpperCase(),
		color,
		position,
	}));

	chart.setOption(
		{
			xAxis: [{ data: labels }, { data: labels }],
			series: [
				{
					data: distribution.percentages || [],
					markLine: {
						data: percentileMarkers.map((marker) => ({
							xAxis: labels[marker.binIndex],
							lineStyle: { color: marker.color, type: "dashed" },
							label: {
								formatter: () => `${marker.label}: ${marker.ms}ms`,
								color: marker.color,
								position: marker.position,
								fontFamily: CHART_FONT_FAMILY,
								fontSize: CHART_FONT_SIZE,
							},
						})),
					},
				},
				{ data: bandData },
			],
		},
		{ notMerge: false },
	);
}

const RESPONSE_TIME_BANDS = [
	{ max: 500, color: "#1E8A4C", label: "Fast" },
	{ max: 1000, color: "#6FCF6F", label: "Good" },
	{ max: 2000, color: "#F2C40C", label: "Mediocre" },
	{ max: 4000, color: "#E8730A", label: "Bad" },
	{ max: Infinity, color: "#D1340B", label: "Unacceptable" },
];

const RESPONSE_TIME_LABEL_SPACING_PX = 64;

function responseTimeBandColor(ms) {
	return (RESPONSE_TIME_BANDS.find((band) => ms < band.max) || RESPONSE_TIME_BANDS[RESPONSE_TIME_BANDS.length - 1])
		.color;
}

function responseTimeBandBoundaries() {
	return RESPONSE_TIME_BANDS.filter((band) => Number.isFinite(band.max)).map((band) => ({
		ms: band.max,
		color: band.color,
	}));
}

function updateResponseTimeHeatmapChart(chart, days, selectedStart, selectedEnd) {
	const inkColor = cpColor("--medium-text-color");
	const backgroundRgb = cssColorToRgb(cpColor("--white"));
	const hairlineRgb = cssColorToRgb(cpColor("--hairline-color"), cpColor("--white"));
	const noDataColor = rgbToHex(mixRgb(hairlineRgb, backgroundRgb, 0.35));
	const chunks = heatmapYearChunks(selectedStart, selectedEnd);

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
					const [date, avgMs] = params.value;
					const day = formatShortDate(date);

					return params.data.sampleCount > 0
						? `<b>${day}</b><br>avg: ${avgMs}ms`
						: `<b>${day}</b><br>No data`;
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
						value: [day.date, day.avgMs],
						sampleCount: day.sampleCount,
						itemStyle: {
							color: day.sampleCount > 0 ? responseTimeBandColor(day.avgMs) : noDataColor,
						},
					})),
			})),
		},
		{ notMerge: true },
	);

	chart.resize();
}

function formatMs(ms) {
	return typeof ms === "number" ? `${Math.round(ms)}ms` : "—";
}

function updateResponseTimeStatTiles(statsEl, body) {
	if (!statsEl) return;

	const cacheHitEl = statsEl.querySelector('[data-stat="cacheHit"]');
	const p50El = statsEl.querySelector('[data-stat="p50"]');
	const p90El = statsEl.querySelector('[data-stat="p90"]');
	const p99El = statsEl.querySelector('[data-stat="p99"]');
	const distribution = body.distribution || {};

	if (cacheHitEl) {
		cacheHitEl.textContent = typeof body.cacheHitPercent === "number" ? `${body.cacheHitPercent.toFixed(1)}%` : "—";
	}
	if (p50El) p50El.textContent = formatMs(distribution.p50Ms);
	if (p90El) p90El.textContent = formatMs(distribution.p90Ms);
	if (p99El) p99El.textContent = formatMs(distribution.p99Ms);
}

export function initResponseTimeField(fieldEl) {
	const elementId = fieldEl.getAttribute("data-element-id");
	const timeChartEl = fieldEl.querySelector("[data-response-time-chart]");
	const componentsChartEl = fieldEl.querySelector("[data-response-time-components-chart]");
	const requestVolumeChartEl = fieldEl.querySelector("[data-request-volume-chart]");
	const distributionChartEl = fieldEl.querySelector("[data-response-time-distribution-chart]");
	const heatmapChartEl = fieldEl.querySelector("[data-response-time-heatmap-chart]");
	const statsEl = fieldEl.querySelector("[data-response-time-stats]");

	if (!elementId || !timeChartEl || !componentsChartEl || !requestVolumeChartEl || !distributionChartEl || !heatmapChartEl) return;

	const timeChart = echarts.init(timeChartEl);
	timeChart.setOption(emptyResponseTimeChartOption());
	observeResize(timeChartEl, timeChart);

	const componentsChart = echarts.init(componentsChartEl);
	componentsChart.setOption(emptyResponseTimeComponentsChartOption());
	observeResize(componentsChartEl, componentsChart);

	const requestVolumeChart = echarts.init(requestVolumeChartEl);
	requestVolumeChart.setOption(emptyRequestVolumeChartOption());
	observeResize(requestVolumeChartEl, requestVolumeChart);

	const distributionChart = echarts.init(distributionChartEl);
	distributionChart.setOption(emptyResponseTimeDistributionChartOption());
	observeResize(distributionChartEl, distributionChart);

	const heatmapChart = echarts.init(heatmapChartEl);
	const [placeholderStart, placeholderEnd] = placeholderHeatmapRange();
	updateResponseTimeHeatmapChart(heatmapChart, [], placeholderStart, placeholderEnd);
	observeResize(heatmapChartEl, heatmapChart);

	function load(dateRange, startDate, endDate) {
		timeChart.showLoading();
		componentsChart.showLoading();
		distributionChart.showLoading();

		const params = { elementId, dateRange };
		if (startDate) params.startDate = startDate;
		if (endDate) params.endDate = endDate;

		fetch(Craft.getActionUrl("harbour/monitors/response-time-series", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				timeChart.hideLoading();
				componentsChart.hideLoading();
				distributionChart.hideLoading();
				updateResponseTimeChart(
					timeChart,
					body.points || [],
					body.resolutionMinutes,
					body.selectedStart,
					body.selectedEnd,
				);
				updateResponseTimeComponentsChart(
					componentsChart,
					(body.components || {}).points || [],
					(body.components || {}).resolutionMinutes,
					body.selectedStart,
					body.selectedEnd,
				);
				updateResponseTimeDistributionChart(distributionChart, body.distribution || {});
				updateResponseTimeStatTiles(statsEl, body);
			})
			.catch(() => {
				timeChart.hideLoading();
				componentsChart.hideLoading();
				distributionChart.hideLoading();
				showChartError(timeChart, "Couldn’t load response-time data");
				showChartError(componentsChart, "Couldn’t load response-time data");
				showChartError(distributionChart, "Couldn’t load response-time data");
				updateResponseTimeStatTiles(statsEl, {});
			});

		heatmapChart.showLoading();

		fetch(Craft.getActionUrl("harbour/monitors/response-time-heatmap", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				heatmapChart.hideLoading();
				updateResponseTimeHeatmapChart(heatmapChart, body.days || [], body.selectedStart, body.selectedEnd);
			})
			.catch(() => {
				heatmapChart.hideLoading();
				showChartError(heatmapChart, "Couldn’t load response-time data");
			});

		requestVolumeChart.showLoading();

		fetch(Craft.getActionUrl("harbour/monitors/request-volume-series", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				requestVolumeChart.hideLoading();
				updateRequestVolumeChart(
					requestVolumeChart,
					body.points || [],
					body.resolutionMinutes,
					body.selectedStart,
					body.selectedEnd,
				);
			})
			.catch(() => {
				requestVolumeChart.hideLoading();
				showChartError(requestVolumeChart, "Couldn’t load request-volume data");
			});
	}

	fieldEl.addEventListener("harbour:dateRangeChange", (event) => {
		load(event.detail.dateRange, event.detail.startDate, event.detail.endDate);
	});

	load("thisYear", null, null);
}
