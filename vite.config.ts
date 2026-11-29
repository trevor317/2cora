import { fileURLToPath, URL } from "node:url";
import react from "@vitejs/plugin-react";
import { defineConfig } from "vite";

// Builds the React workspace into public/assets/glassy/ so the PHP pages can
// mount it with a plain <script type="module"> tag (no Node runtime in prod).
export default defineConfig({
  plugins: [react()],
  // Vite's publicDir must stay off: the build target lives inside public/.
  publicDir: false,
  resolve: {
    alias: {
      "@": fileURLToPath(new URL("./", import.meta.url)),
    },
  },
  build: {
    outDir: "public/assets/glassy",
    emptyOutDir: true,
    cssCodeSplit: false,
    modulePreload: false,
    rollupOptions: {
      input: fileURLToPath(new URL("./src/glassy/main.tsx", import.meta.url)),
      output: {
        entryFileNames: "app.js",
        chunkFileNames: "chunk-[name].js",
        assetFileNames: (asset) =>
          asset.names?.[0]?.endsWith(".css") ? "app.css" : "assets/[name][extname]",
      },
    },
  },
});
