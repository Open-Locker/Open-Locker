const { defineConfig, globalIgnores } = require('eslint/config');
const expoConfig = require('eslint-config-expo/flat');
const eslintPluginPrettierRecommended = require('eslint-plugin-prettier/recommended');

const EFFECT_MESSAGE =
  'Derive the value during render, use RTK Query for server data, or handle it in the event handler. ' +
  'If you must sync with an external system, put the effect in a custom hook in src/hooks/ or a use*.ts file.';

module.exports = defineConfig([
  globalIgnores(['dist/*', '.expo/*']),
  expoConfig,
  eslintPluginPrettierRecommended,
  {
    rules: {
      'react-hooks/preserve-manual-memoization': 'error',
      'react-hooks/refs': 'error',
      'react-hooks/set-state-in-effect': 'error',
      // Words that defend a workaround. Fix the root cause, or open an issue and link it.
      'no-warning-comments': [
        'error',
        { terms: ['hack', 'workaround', 'kludge'], location: 'anywhere' },
      ],
    },
  },
  {
    // Screens and components do not call effects. Custom hooks hold them.
    // No brace globs: the minimatch that ESLint loads here cannot expand them.
    files: ['app/**/*.ts', 'app/**/*.tsx', 'components/**/*.tsx', 'src/**/*.ts', 'src/**/*.tsx'],
    ignores: ['src/hooks/**', '**/use*.ts', '**/use*.tsx', '**/*.test.ts', '**/*.test.tsx'],
    rules: {
      'no-restricted-syntax': [
        'error',
        ...['useEffect', 'useLayoutEffect'].flatMap((hook) => [
          { selector: `CallExpression[callee.name='${hook}']`, message: EFFECT_MESSAGE },
          {
            selector: `CallExpression[callee.object.name='React'][callee.property.name='${hook}']`,
            message: EFFECT_MESSAGE,
          },
        ]),
      ],
    },
  },
  {
    files: ['**/*.test.js', '**/*.test.ts', '**/*.test.tsx'],
    rules: {
      'no-undef': 'off',
    },
  },
]);
