// Zod schemas for hr-front from docs/openapi.json (`composer docs:types`; output is git-ignored, never committed).
module.exports = {
    hr: {
        input: '../docs/openapi.json',
        output: { client: 'zod', target: '../storage/app/frontend-types/hr-api.zod.ts', mode: 'single' },
    },
};
