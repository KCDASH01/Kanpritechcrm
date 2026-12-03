import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// Set server-side timezone before Next.js boots
process.env.TZ = 'Asia/Kolkata';

function buildRelease() {
  const configured = [process.env.GROWNEQ_RELEASE_SHA, process.env.NEXT_PUBLIC_RELEASE_SHA]
    .map(value => value?.trim()).find(value => value && value !== 'unknown');
  if (configured) return configured;

  try {
    return execFileSync('git', ['rev-parse', '--verify', 'HEAD'], {
      cwd: fileURLToPath(new URL('.', import.meta.url)),
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    }).trim();
  } catch {
    return '';
  }
}

/** @type {import('next').NextConfig} */
const nextConfig = {
  reactStrictMode: true,
  env: {
    GROWNEQ_BUILD_RELEASE_SHA: buildRelease(),
  },
};

export default nextConfig;
