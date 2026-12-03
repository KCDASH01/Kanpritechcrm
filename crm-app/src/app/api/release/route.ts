import { NextResponse } from 'next/server';

const FEATURE_SET = 'lead-management-v2';

export const dynamic = 'force-dynamic';

export function GET() {
  const release = [process.env.GROWNEQ_RELEASE_SHA, process.env.NEXT_PUBLIC_RELEASE_SHA, process.env.GROWNEQ_BUILD_RELEASE_SHA]
    .map(value => value?.trim()).find(value => value && value !== 'unknown') ?? 'unknown';
  return NextResponse.json(
    {
      application: 'Growneq CRM',
      release,
      feature_set: FEATURE_SET,
      features: [
        'employee-lead-transfer',
        'bulk-lead-reassignment',
        'employee-lead-summary',
        'anchored-lead-action-menu',
        'lead-work-management',
        'next-follow-up',
      ],
    },
    {
      headers: {
        'Cache-Control': 'no-store, max-age=0',
        'X-Growneq-Feature-Set': FEATURE_SET,
      },
    },
  );
}
