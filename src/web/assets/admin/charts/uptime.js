import {
	CHART_FONT_FAMILY,
	CHART_FONT_SIZE,
	HEATMAP_CELL_SIZE,
	HEATMAP_ROW_CELLS_HEIGHT,
	HEATMAP_ROW_HEIGHT,
	HEATMAP_ROW_TOP,
	bucketStartMs,
	cpColor,
	echarts,
	formatDateTime,
	formatShortDate,
	heatmapYearChunks,
	observeResize,
	showChartError,
} from "./shared.js";

function formatDurationMinutes(minutes) {
	if (minutes === null || minutes === undefined) return "—";

	const totalMinutes = Math.round(minutes);
	const hours = Math.floor(totalMinutes / 60);
	const mins = totalMinutes % 60;

	if (hours === 0) return `${mins}m`;
	if (mins === 0) return `${hours}h`;

	return `${hours}h ${mins}m`;
}

function updateUptimeStatTiles(statsEl, body) {
	if (!statsEl) return;

	const uptimeEl = statsEl.querySelector('[data-stat="uptime"]');
	const totalEl = statsEl.querySelector('[data-stat="totalOutages"]');
	const avgDurationEl = statsEl.querySelector('[data-stat="avgOutageDuration"]');
	const longestDurationEl = statsEl.querySelector('[data-stat="longestOutageDuration"]');

	if (uptimeEl) {
		uptimeEl.textContent = typeof body.uptimePercent === "number" ? `${body.uptimePercent.toFixed(2)}%` : "—";
	}
	if (totalEl) {
		if (typeof body.totalOutages !== "number") {
			totalEl.textContent = "—";
		} else if (body.totalOutages > 0 && typeof body.totalDowntimeMinutes === "number") {
			totalEl.textContent = `${body.totalOutages} (${formatDurationMinutes(body.totalDowntimeMinutes)})`;
		} else {
			totalEl.textContent = String(body.totalOutages);
		}
	}
	if (avgDurationEl) avgDurationEl.textContent = formatDurationMinutes(body.averageOutageDurationMinutes);
	if (longestDurationEl) longestDurationEl.textContent = formatDurationMinutes(body.longestOutageDurationMinutes);
}

/**
 * Severity bands for the uptime heatmap, worst-first like `RESPONSE_TIME_BANDS`
 * — unlike that one (fixed ms thresholds) or `INCIDENT_BANDS` (relative to
 * the worst day in range), these are fixed uptime-% thresholds: 100% is
 * always "perfect" regardless of what range is selected, the same way a
 * calendar heatmap on a real status page works.
 */
const UPTIME_BANDS = [
	{ min: 100, color: "#1E8A4C" },
	{ min: 99.9, color: "#6FCF6F" },
	{ min: 99, color: "#F2C40C" },
	{ min: 95, color: "#E8730A" },
	{ min: 0, color: "#D1340B" },
];

function uptimeHeatmapColor(uptimePercent) {
	return (UPTIME_BANDS.find((band) => uptimePercent >= band.min) || UPTIME_BANDS[UPTIME_BANDS.length - 1]).color;
}

function updateUptimeHeatmapChart(chart, days) {
	if (days.length === 0) {
		showChartError(chart, "No data yet");
		return;
	}

	const inkColor = cpColor("--medium-text-color");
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
					const [date, uptimePercent] = params.value;
					const day = formatShortDate(date);

					return `<b>${day}</b><br>${uptimePercent.toFixed(2)}% uptime`;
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
						value: [day.date, day.uptimePercent],
						itemStyle: { color: uptimeHeatmapColor(day.uptimePercent) },
					})),
			})),
		},
		{ notMerge: true },
	);

	chart.resize();
}

/**
 * Short label for one of Bouy's `DiagnosticsService::STAGE_*` strings.
 */
const STAGE_LABELS = {
	dns: "DNS",
	tcp: "TCP",
	tls: "TLS",
	timeout: "Timeout",
	http: "HTTP",
	unknown: "Unknown",
};

function stageLabel(stage) {
	return STAGE_LABELS[stage] || stage;
}

/**
 * Builds the "Started" / "Duration" / "Cause" / "Message" table for the
 * Uptime tab's outage list — plain DOM construction (not an `innerHTML`
 * template) specifically so `episode.message` — free-form text from
 * Bouy's curl-error classification, not from a fixed vocabulary the way
 * `failureStage` is — never has to be trusted as safe markup; `textContent`
 * handles the escaping for us.
 *
 * `episode.durationSeconds` (as returned by `actionDowntimeStats()`) is
 * deliberately *not* used here — it's clamped to whatever range is
 * currently picked, correct for that endpoint's own sums, but not what
 * this list should show: the real, unclamped length of the outage
 * itself, computed straight from `startedAt`/`endedAt`.
 *
 * @param {HTMLElement} listEl
 * @param {Array} episodes
 */
function renderOutageList(listEl, episodes) {
	if (!listEl) return;

	listEl.innerHTML = "";

	if (episodes.length === 0) {
		const empty = document.createElement("p");
		empty.className = "zilch small";
		empty.textContent = "No outages in this range.";
		listEl.appendChild(empty);
		return;
	}

	const table = document.createElement("table");
	table.className = "data fullwidth";

	const thead = document.createElement("thead");
	const headRow = document.createElement("tr");
	["Started", "Duration", "Cause", "Message"].forEach((label) => {
		const th = document.createElement("th");
		th.textContent = label;
		headRow.appendChild(th);
	});
	thead.appendChild(headRow);
	table.appendChild(thead);

	const tbody = document.createElement("tbody");

	// Most recent first — `getReportForRange()` on the Bouy side returns
	// oldest first.
	[...episodes].reverse().forEach((episode) => {
		const row = document.createElement("tr");

		const startedAtMs = bucketStartMs(episode.startedAt);
		const endedAtMs = bucketStartMs(episode.endedAt);

		const startedCell = document.createElement("td");
		startedCell.textContent = formatDateTime(new Date(startedAtMs).toISOString());
		row.appendChild(startedCell);

		const durationCell = document.createElement("td");
		durationCell.textContent = formatDurationMinutes((endedAtMs - startedAtMs) / 60000);
		row.appendChild(durationCell);

		const causeCell = document.createElement("td");
		causeCell.textContent =
			episode.initialFailureStage === episode.failureStage
				? stageLabel(episode.failureStage)
				: `${stageLabel(episode.initialFailureStage)} → ${stageLabel(episode.failureStage)}`;
		row.appendChild(causeCell);

		const messageCell = document.createElement("td");
		messageCell.className = "harbour-outage-message";
		messageCell.textContent = episode.message || "";
		row.appendChild(messageCell);

		tbody.appendChild(row);
	});

	table.appendChild(tbody);
	listEl.appendChild(table);
}

export function initUptimeField(fieldEl) {
	const elementId = fieldEl.getAttribute("data-element-id");
	const heatmapChartEl = fieldEl.querySelector("[data-uptime-heatmap-chart]");
	const statsEl = fieldEl.querySelector("[data-uptime-stats]");
	const outageListEl = fieldEl.querySelector("[data-outage-list]");

	if (!elementId || !heatmapChartEl) return;

	const heatmapChart = echarts.init(heatmapChartEl);
	observeResize(heatmapChartEl, heatmapChart);

	function load(dateRange, startDate, endDate) {
		const params = { elementId, dateRange };
		if (startDate) params.startDate = startDate;
		if (endDate) params.endDate = endDate;

		fetch(Craft.getActionUrl("harbour/monitors/downtime-stats", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				updateUptimeStatTiles(statsEl, body);
				renderOutageList(outageListEl, body.episodes || []);
			})
			.catch(() => {
				updateUptimeStatTiles(statsEl, {});
				renderOutageList(outageListEl, []);
			});

		heatmapChart.showLoading();

		fetch(Craft.getActionUrl("harbour/monitors/uptime-heatmap", params), {
			headers: { Accept: "application/json" },
		})
			.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
			.then(({ ok, body }) => {
				if (!ok) throw new Error(body.message || "Request failed");

				heatmapChart.hideLoading();
				updateUptimeHeatmapChart(heatmapChart, body.days || []);
			})
			.catch(() => {
				heatmapChart.hideLoading();
				showChartError(heatmapChart, "Couldn’t load uptime data");
			});
	}

	fieldEl.addEventListener("harbour:dateRangeChange", (event) => {
		load(event.detail.dateRange, event.detail.startDate, event.detail.endDate);
	});

	load("thisYear", null, null);
}
