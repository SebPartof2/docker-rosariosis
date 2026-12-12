import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Served by Apache at /next/ inside the RosarioSIS container.
// `npm run dev`: everything but /next/ goes to the local RosarioSIS (dev/docker-compose.yml),
// so the session cookie stays same-origin.
const rosario = process.env.ROSARIO_URL ?? 'http://localhost:8095';

export default defineConfig({
  base: '/next/',
  plugins: [react()],
  build: { outDir: 'dist', sourcemap: false },
  server: {
    port: 5173,
    proxy: {
      '^/(?!next/|@|node_modules|src/).*': { target: rosario, changeOrigin: false },
    },
  },
});
