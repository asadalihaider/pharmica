import { defineConfig } from "vitest/config";

// JSX is transformed by Vite itself (automatic runtime); no plugin dependency (build-log.md slice 4).
export default defineConfig({
  test: {
    environment: "jsdom",
    env: { TZ: "Asia/Karachi" },
    setupFiles: ["src/test-setup.ts"],
    include: ["src/**/*.test.{ts,tsx}"],
  },
});
