---
description: Explain backend-to-mobile API generation flow
globs: mobile-app/{openapi-codegen.config.js,package.json,src/store/baseApi.ts,src/store/generatedApi.ts}
alwaysApply: false
---

# API Generation Flow (Backend -> Mobile)

- Scramble serves the live OpenAPI source at `/docs/api.json`.
- `openapi-codegen.config.js` defines the schema from either:
  - `EXPO_PUBLIC_API_BASE_URL` + `/docs/api.json` (normal local regeneration), or
  - `OPENAPI_SCHEMA_PATH` pointing at a local OpenAPI JSON file (CI drift check)
- `apiFile`: `./src/store/baseApi.ts`
- `outputFile`: `./src/store/generatedApi.ts` (override with `OPENAPI_OUTPUT_FILE` for CI)
- `exportName`: `openLockerApi`

## Commands

```bash
# Run from mobile-app with the backend reachable at EXPO_PUBLIC_API_BASE_URL.
pnpm run generate:api
```

The command regenerates RTK Query hooks and then runs TypeScript checking.

For full post-generation quality checks, run:

```bash
pnpm run quality:api
```

## Editing rules

- Do edit `src/store/baseApi.ts` for shared base query behavior (headers, auth, base URL).
- Never manually edit `src/store/generatedApi.ts` because it is fully generated.
- If endpoint names or request/response types change, regenerate first and then update consumer code (screens/hooks/services), not the generated file.
- After backend endpoint/schema changes, regenerate against the running backend.
- Always run a TypeScript check after generation (already enforced by `generate:api`).
