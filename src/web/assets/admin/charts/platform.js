/**
 * Fills in the Software tab's "Platform" table — no date-range picker to
 * wire up here (see `MonitorSoftwareField::platformTableHtml()`'s own
 * docblock on why), just one fetch on mount. The Update/Support/
 * Vulnerabilities cells' markup (`component.updateHtml`/`supportHtml`/
 * `vulnerabilitiesHtml`) is real HTML precomputed server-side by
 * `MonitorsController::actionPlatform()` — trusted, from Harbour's own
 * PHP, set via `innerHTML` rather than built as one-off badges here, same
 * convention the Composer/npm `Craft.VueAdminTable`s' own status/
 * vulnerabilities columns already use. `vulnerabilitiesHtml` is the same
 * total+range+"Details" (or checkmark "none") the element index's own
 * "Vulnerabilities" column shows (see `Vulnerabilities::summaryHtml()`),
 * scoped to just this one component — its "Details" button needs the
 * page's own delegated click listener already bound (`actionSoftware()`
 * calls `Vulnerabilities::registerSlideoutJs()`), not anything this
 * module sets up itself.
 *
 * @param {HTMLElement} fieldEl
 */
export function initPlatformField(fieldEl) {
	const elementId = fieldEl.getAttribute("data-element-id");
	const tableEl = fieldEl.querySelector("[data-platform-table]");
	const tbody = tableEl ? tableEl.querySelector("tbody") : null;

	if (!elementId || !tbody) return;

	fetch(Craft.getActionUrl("harbour/monitors/platform", { elementId }), {
		headers: { Accept: "application/json" },
	})
		.then((response) => response.json().then((body) => ({ ok: response.ok, body })))
		.then(({ ok, body }) => {
			if (!ok) throw new Error(body.message || "Request failed");

			tbody.innerHTML = "";

			(body.components || []).forEach((component) => {
				const row = document.createElement("tr");

				const labelCell = document.createElement("td");
				labelCell.textContent = component.label;
				row.appendChild(labelCell);

				const installedCell = document.createElement("td");
				installedCell.textContent = component.installedVersion;
				row.appendChild(installedCell);

				const latestCell = document.createElement("td");
				latestCell.textContent = component.latestVersion || "—";
				row.appendChild(latestCell);

				const updateCell = document.createElement("td");
				updateCell.innerHTML = component.updateHtml || "";
				row.appendChild(updateCell);

				const supportCell = document.createElement("td");
				supportCell.innerHTML = component.supportHtml || "";
				row.appendChild(supportCell);

				const vulnerabilitiesCell = document.createElement("td");
				vulnerabilitiesCell.innerHTML = component.vulnerabilitiesHtml || "";
				row.appendChild(vulnerabilitiesCell);

				tbody.appendChild(row);
			});
		})
		.catch(() => {
			tbody.innerHTML = "";

			const row = document.createElement("tr");
			const cell = document.createElement("td");
			cell.colSpan = 6;
			cell.className = "zilch small";
			cell.textContent = "Couldn’t load platform data";
			row.appendChild(cell);
			tbody.appendChild(row);
		});
}
