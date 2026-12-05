// Load .env (if present) so EXPO_PUBLIC_API_BASE_URL is available; in CI the
// variable may already be set in the environment, so a missing file is fine.
try {
  process.loadEnvFile();
} catch {
  // no .env file — rely on the ambient environment
}

const schemaPath = process.env.OPENAPI_SCHEMA_PATH;
const base = process.env.EXPO_PUBLIC_API_BASE_URL;

let schemaFile;
if (schemaPath) {
  schemaFile = schemaPath;
} else if (base) {
  schemaFile = new URL('/docs/api.json', base).href;
} else {
  throw new Error(
    'Set EXPO_PUBLIC_API_BASE_URL in .env for live codegen, or OPENAPI_SCHEMA_PATH to a local OpenAPI JSON file.',
  );
}

const outputFile = process.env.OPENAPI_OUTPUT_FILE ?? './src/store/generatedApi.ts';

module.exports = {
  schemaFile,
  apiFile: './src/store/baseApi.ts',
  apiImport: 'baseApi',
  outputFile,
  exportName: 'openLockerApi',
  hooks: true,
  tag: true,
};
