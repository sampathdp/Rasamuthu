import type { NextConfig } from "next";

/**
 * STATIC_EXPORT=1 (set by the deploy workflow) writes a plain static site to `out/`, served by Apache
 * next to the Laravel API on the same origin. Without it the normal server build is used for `next dev`.
 */
const staticExport = process.env.STATIC_EXPORT === "1";

const nextConfig: NextConfig = {
  ...(staticExport ? { output: "export" as const, trailingSlash: true, images: { unoptimized: true } } : {}),
  cacheComponents: true,
  partialPrefetching: true,
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
};

export default nextConfig;
