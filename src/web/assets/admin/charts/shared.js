import { BarChart, HeatmapChart, LineChart, ScatterChart } from "echarts/charts";
import {
	CalendarComponent,
	GridComponent,
	LegendComponent,
	MarkLineComponent,
	TitleComponent,
	TooltipComponent,
} from "echarts/components";
import * as echarts from "echarts/core";
import { CanvasRenderer } from "echarts/renderers";

echarts.use([
	BarChart,
	LineChart,
	HeatmapChart,
	ScatterChart,
	CalendarComponent,
	GridComponent,
	LegendComponent,
	MarkLineComponent,
	TitleComponent,
	TooltipComponent,
	CanvasRenderer,
]);

export { echarts };

export function readJsonAttr(el, name, fallback) {
	const raw = el.getAttribute(name);
	if (!raw) return fallback;

	try {
		return JSON.parse(raw);
	} catch {
		return fallback;
	}
}

export function cpColor(name) {
	return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
}

export const CHART_FONT_FAMILY = "system-ui";
export const CHART_FONT_SIZE = 14;

export function formatShortDate(isoDate) {
	return new Date(`${isoDate}T00:00:00`).toLocaleDateString(undefined, {
		day: "numeric",
		month: "short",
	});
}

export function formatDateTime(isoDateTime) {
	return new Date(isoDateTime).toLocaleString(undefined, {
		day: "numeric",
		month: "short",
		hour: "2-digit",
		minute: "2-digit",
	});
}

export function formatAxisDay(ms) {
	return new Date(ms).toLocaleDateString(undefined, {
		day: "numeric",
		month: "short",
	});
}

export function formatAxisTime(ms) {
	return new Date(ms).toLocaleTimeString(undefined, {
		hour: "2-digit",
		minute: "2-digit",
	});
}

export function observeResize(el, chart) {
	new ResizeObserver(() => chart.resize()).observe(el);
}

export function bucketStartMs(bucketStart) {
	return new Date(bucketStart.replace(" ", "T") + "Z").getTime();
}

export function showChartError(chart, message) {
	chart.clear();
	chart.setOption({
		title: {
			show: true,
			text: message,
			left: "center",
			top: "middle",
			textStyle: {
				color: cpColor("--medium-text-color"),
				fontFamily: CHART_FONT_FAMILY,
				fontSize: CHART_FONT_SIZE,
				fontWeight: "normal",
			},
		},
	});
}

export function rgbToHex([r, g, b]) {
	return "#" + [r, g, b].map((c) => Math.round(c).toString(16).padStart(2, "0")).join("");
}

export function mixRgb(a, b, t) {
	return a.map((c, i) => c + (b[i] - c) * t);
}

export function cssColorToRgb(color, backdrop) {
	const canvas = document.createElement("canvas");
	canvas.width = canvas.height = 1;

	const ctx = canvas.getContext("2d");
	if (backdrop) {
		ctx.fillStyle = backdrop;
		ctx.fillRect(0, 0, 1, 1);
	}
	ctx.fillStyle = color;
	ctx.fillRect(0, 0, 1, 1);

	return Array.from(ctx.getImageData(0, 0, 1, 1).data.slice(0, 3));
}

// Shared by every per-monitor calendar heatmap (response-time, incidents,
// uptime) so their rows line up the same way and stay in sync if this
// layout ever changes.
export const HEATMAP_ROW_TOP = 24;
export const HEATMAP_CELL_SIZE = 24;
export const HEATMAP_ROW_CELLS_HEIGHT = HEATMAP_CELL_SIZE * 7;
export const HEATMAP_ROW_HEIGHT = HEATMAP_ROW_TOP + HEATMAP_ROW_CELLS_HEIGHT + 8;

export function heatmapYearChunks(startIso, endIso) {
	const chunks = [];
	let chunkStart = startIso;

	while (chunkStart <= endIso) {
		const year = chunkStart.slice(0, 4);
		const yearEnd = `${year}-12-31`;
		const chunkEnd = yearEnd < endIso ? yearEnd : endIso;

		chunks.push([chunkStart, chunkEnd]);
		chunkStart = `${Number(year) + 1}-01-01`;
	}

	return chunks;
}
