import { defineConfig } from "vite";

const HTTP_PORT = 3006;

export default defineConfig(({ command }) => ({
	base: command === "serve" ? "" : "/dist/",
	build: {
		outDir: "./src/web/assets/dist",
		manifest: true,
		emptyOutDir: true,
		rollupOptions: {
			// `admin.scss` is its own entry, separate from `admin.js` —
			// it's a few KB of layout classes shared by almost every
			// Harbour CP page, while `admin.js` is the much heavier
			// echarts-backed bundle only the chart pages need. Bundling
			// them together would mean any page that skips the JS (the
			// Monitor edit screen's own sidebar, the Software tile
			// page) loses this shared CSS too — see `PluginTrait::
			// registerSharedCss()`/`registerAdminAssets()`.
			input: ["src/web/assets/admin/admin.js", "src/web/assets/admin/admin.scss"],
		},
	},
	server: {
		host: "0.0.0.0",
		port: HTTP_PORT,
		strictPort: true,
		cors: true,
		allowedHosts: ["noahws.ddev.site"],
	},
}));
