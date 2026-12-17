/**
 * @jest-environment node
 */
const { spawnSync } = require('node:child_process');
const { mkdtempSync, readFileSync, rmSync, writeFileSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');

// Scramble writes the OpenAPI version of its own release, so the codegen must
// accept new 3.1.x documents (#467). The CLI runs in a child process, as in
// `pnpm generate:api`, because the parser treats the jest-expo environment
// as a browser.
describe('OpenAPI codegen', () => {
  const dir = mkdtempSync(join(tmpdir(), 'openapi-codegen-'));
  afterAll(() => rmSync(dir, { recursive: true, force: true }));

  it('generates the client from an OpenAPI 3.1.2 document', () => {
    const schemaFile = join(dir, 'openapi.json');
    const outputFile = join(dir, 'generatedApi.ts');
    writeFileSync(
      schemaFile,
      JSON.stringify({
        openapi: '3.1.2',
        info: { title: 'Open-Locker', version: '1' },
        paths: {
          '/ping': {
            get: { operationId: 'ping', responses: { 200: { description: 'OK' } } },
          },
        },
      }),
    );

    const result = spawnSync(
      join(process.cwd(), 'node_modules', '.bin', 'rtk-query-codegen-openapi'),
      ['openapi-codegen.config.js'],
      {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: { ...process.env, OPENAPI_SCHEMA_PATH: schemaFile, OPENAPI_OUTPUT_FILE: outputFile },
      },
    );

    expect(result.stderr).not.toMatch(/Unsupported OpenAPI version/);
    expect(result.status).toBe(0);
    expect(readFileSync(outputFile, 'utf8')).toContain('usePingQuery');
  }, 60_000);
});
