export default [
  {
    ignores: ["source/assets/vendor/**", "node_modules/**", "vendor/**", "source/vendor/**", "playwright-report/**", "test-results/**"],
  },
  {
    files: ["source/assets/*.js"],
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: "script",
      globals: {
        window: "readonly", document: "readonly", navigator: "readonly", location: "readonly",
        history: "readonly", URL: "readonly", URLSearchParams: "readonly", AbortController: "readonly", DOMException: "readonly",
        fetch: "readonly", setTimeout: "readonly", clearTimeout: "readonly", console: "readonly",
        jQuery: "readonly", $: "readonly", L: "readonly", FormData: "readonly",
      },
    },
    rules: { "no-undef": "error", "no-unused-vars": "error", "eqeqeq": "error" },
  },
  {
    files: ["tools/**/*.mjs", "tests/integration/http/*.mjs", "tests/integration/browser/*.mjs"],
    languageOptions: { ecmaVersion: 2022, sourceType: "module", globals: { process: "readonly", console: "readonly", Buffer: "readonly", setTimeout: "readonly", URL: "readonly" } },
    rules: { "no-undef": "error", "no-unused-vars": "error" },
  },
];
