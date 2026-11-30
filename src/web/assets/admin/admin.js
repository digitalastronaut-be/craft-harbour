import { initIncidentsField, renderOccurrenceChart } from "./charts/incidents.js";
import { initMaintenanceField } from "./charts/maintenance.js";
import { initPlatformField } from "./charts/platform.js";
import { initResponseTimeField } from "./charts/responseTime.js";
import { initUptimeField } from "./charts/uptime.js";

document.querySelectorAll("[data-occurrence-chart]").forEach(renderOccurrenceChart);
document.querySelectorAll("[data-response-time-field]").forEach(initResponseTimeField);
document.querySelectorAll("[data-incidents-field]").forEach(initIncidentsField);
document.querySelectorAll("[data-uptime-field]").forEach(initUptimeField);
document.querySelectorAll("[data-maintenance-field]").forEach(initMaintenanceField);
document.querySelectorAll("[data-platform-field]").forEach(initPlatformField);
