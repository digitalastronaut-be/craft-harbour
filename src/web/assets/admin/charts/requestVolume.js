import { CHART_FONT_FAMILY, CHART_FONT_SIZE, bucketStartMs, cpColor, formatAxisDay, formatAxisTime, formatDateTime } from "./shared.js";

// Slot 1 (blue) and slot 6 (green) of the validated categorical palette
// (dataviz skill, references/palette.md) — explicit `itemStyle.color` on
// both series, not just `lineStyle.color`, so the legend's dot always
// matches what the line itself renders as rather than falling back to
// ECharts' own default theme palette for the dot.
const ORIGIN_COLOR = "#0594D1";
const ESTIMATED_COLOR = "#008300";

export function emptyRequestVolumeChartOption() {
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
				const rows = params
					.filter((p) => p.value[1] !== null && p.value[1] !== undefined)
					.map((p) => `${p.marker}${p.seriesName}: ${p.value[1]}/min`)
					.join("<br>");

				return `<b>${time}</b><br>${rows}`;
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
			min: 0,
			axisLabel: {
				inside: true,
				verticalAlign: "top",
				padding: [4, 0, 0, 0],
				color: inkColor,
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				formatter: "{value}/min",
				showMinLabel: false,
			},
			splitLine: { lineStyle: { color: hairlineColor, type: "dashed" } },
		},
		series: [
			{
				id: "origin",
				name: "Origin requests",
				type: "line",
				data: [],
				symbol: "none",
				smooth: true,
				itemStyle: { color: ORIGIN_COLOR },
				lineStyle: { color: ORIGIN_COLOR, width: 2 },
			},
			{
				id: "estimated",
				name: "Est. total incl. cache",
				type: "line",
				data: [],
				symbol: "none",
				smooth: true,
				connectNulls: true,
				itemStyle: { color: ESTIMATED_COLOR },
				lineStyle: { color: ESTIMATED_COLOR, width: 1.5, type: "dashed" },
			},
		],
	};
}

export function updateRequestVolumeChart(chart, points, resolutionMinutes, selectedStart, selectedEnd) {
	const toSeries = (key) =>
		points.map((point) => [bucketStartMs(point.bucketStart), point[key] === null ? null : point[key]]);

	const formatTick = (resolutionMinutes || 0) >= 1440 ? formatAxisDay : formatAxisTime;

	chart.setOption(
		{
			xAxis: {
				min: new Date(selectedStart).getTime(),
				max: new Date(selectedEnd).getTime(),
				axisLabel: { formatter: formatTick },
			},
			series: [
				{ id: "origin", data: toSeries("requestsPerMinute") },
				{ id: "estimated", data: toSeries("estimatedRpm") },
			],
		},
		{ notMerge: false },
	);
}
