import js from '@eslint/js';
import globals from 'globals';
import reactPlugin from '@eslint-react/eslint-plugin';
import queryPlugin from '@tanstack/eslint-plugin-query';
import reactHooks from 'eslint-plugin-react-hooks';
import reactRefresh from 'eslint-plugin-react-refresh';
import tseslint from 'typescript-eslint';
import { defineConfig, globalIgnores } from 'eslint/config';

const reactHookMigrationWarnings = Object.fromEntries(
    Object.entries(reactHooks.configs.flat.recommended.rules).map(([rule, setting]) => [
        rule,
        Array.isArray(setting) ? ['warn', ...setting.slice(1)] : 'warn',
    ]),
);

export default defineConfig([
    globalIgnores([
        'dist',
        'e2e/dist',
        'e2e/reliability-dist',
        'e2e/test-results',
        'playwright-report',
        'coverage',
        'node_modules',
    ]),
    {
        files: ['**/*.{js,jsx}'],
        extends: [
            js.configs.recommended,
            reactHooks.configs.flat.recommended,
            reactRefresh.configs.vite,
        ],
        languageOptions: {
            ecmaVersion: 'latest',
            globals: globals.browser,
            parserOptions: {
                ecmaFeatures: { jsx: true },
                sourceType: 'module',
            },
        },
        rules: {
            'no-unused-vars': [
                'error',
                {
                    argsIgnorePattern: '^_',
                    varsIgnorePattern: '^[A-Z_]',
                },
            ],
        },
    },
    {
        files: ['**/*.{ts,tsx}'],
        extends: [
            ...tseslint.configs.recommended,
            reactPlugin.configs['recommended-typescript'],
            reactHooks.configs.flat.recommended,
            reactRefresh.configs.vite,
            ...queryPlugin.configs['flat/recommended'],
        ],
        languageOptions: {
            ecmaVersion: 'latest',
            globals: globals.browser,
            parserOptions: {
                ecmaFeatures: { jsx: true },
                sourceType: 'module',
            },
        },
        rules: {
            ...reactHookMigrationWarnings,
            'react-hooks/rules-of-hooks': 'error',
            'react-hooks/exhaustive-deps': 'warn',
            '@typescript-eslint/no-explicit-any': 'off',
            '@typescript-eslint/no-unused-vars': [
                'warn',
                {
                    argsIgnorePattern: '^_',
                    caughtErrorsIgnorePattern: '^_',
                    varsIgnorePattern: '^_',
                },
            ],
            '@eslint-react/no-array-index-key': 'warn',
            '@eslint-react/no-nested-component-definitions': 'warn',
            '@eslint-react/exhaustive-deps': 'off',
            '@eslint-react/rules-of-hooks': 'off',
            '@eslint-react/set-state-in-effect': 'off',
            '@eslint-react/static-components': 'off',
            '@eslint-react/no-unstable-context-value': 'warn',
            'react-refresh/only-export-components': [
                'warn',
                {
                    allowConstantExport: true,
                },
            ],
        },
    },
    {
        files: [
            '*.config.{js,ts}',
            'build-zip.js',
            'scripts/**/*.mjs',
            'tests/**/*.{mjs,ts}',
            'e2e/**/*.{ts,tsx,js,jsx}',
        ],
        languageOptions: {
            globals: globals.node,
        },
        rules: {
            'react-refresh/only-export-components': 'off',
        },
    },
]);
