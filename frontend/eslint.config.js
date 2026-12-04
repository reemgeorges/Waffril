import js from '@eslint/js';
import globals from 'globals';
import reactHooks from 'eslint-plugin-react-hooks';
import reactRefresh from 'eslint-plugin-react-refresh';
import tseslint from 'typescript-eslint';

export default tseslint.config(
  { ignores: ['dist', 'dist-bff', 'coverage', 'playwright-report', 'test-results', 'resources'] },
  {
    extends: [js.configs.recommended, ...tseslint.configs.strict],
    files: ['**/*.{ts,tsx}'],
    languageOptions: { ecmaVersion: 2023, globals: { ...globals.browser, ...globals.node } },
    plugins: { 'react-hooks': reactHooks, 'react-refresh': reactRefresh },
    rules: {
      ...reactHooks.configs.recommended.rules,
      'react-refresh/only-export-components': ['warn', { allowConstantExport: true }],
      // Money is never computed client-side: parseFloat/Number on API amounts is banned.
      'no-restricted-globals': [
        'error',
        { name: 'parseFloat', message: 'Money/decimal strings must go through src/shared/money (big.js).' },
      ],
      // The dev OTP peek must never appear in this codebase.
      'no-restricted-syntax': [
        'error',
        {
          selector: 'Literal[value=/api\\/v1\\/dev\\//]',
          message: 'The dev OTP endpoint must never be used by the website.',
        },
        {
          selector: 'Literal[value=/X-Dev-Token/i]',
          message: 'The dev OTP header must never be used by the website.',
        },
      ],
    },
  },
  {
    // Playwright fixtures call `use()`, which is not React's hook.
    files: ['tests/e2e/**/*.ts'],
    rules: { 'react-hooks/rules-of-hooks': 'off' },
  },
  {
    // Tests may assert non-null on fixtures they just built.
    files: ['**/*.test.{ts,tsx}', 'tests/e2e/**/*.ts'],
    rules: { '@typescript-eslint/no-non-null-assertion': 'off' },
  },
  {
    files: ['scripts/**/*.mjs', '*.js'],
    extends: [js.configs.recommended],
    languageOptions: { ecmaVersion: 2023, sourceType: 'module', globals: globals.node },
  },
  {
    // Pre-paint boot script: classic script, ES5-compatible.
    files: ['public/**/*.js'],
    extends: [js.configs.recommended],
    languageOptions: { ecmaVersion: 5, sourceType: 'script', globals: globals.browser },
    rules: { 'no-unused-vars': ['error', { caughtErrors: 'none' }] },
  },
);
