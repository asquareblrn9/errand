// https://docs.expo.dev/guides/using-eslint/
const { defineConfig, globalIgnores } = require('eslint/config');
const expoConfig = require('eslint-config-expo/flat');

module.exports = defineConfig([
  globalIgnores(['dist/*', 'android/*', 'ios/*', 'coverage/*']),
  expoConfig,
  {
    rules: {
      // React Native <Text> shows apostrophes as typed; HTML entities would render literally
      'react/no-unescaped-entities': 'off',
      // Older screens load data in mount effects; kept visible as warnings until
      // they move to React Query. New code should not add more.
      'react-hooks/set-state-in-effect': 'warn',
    },
  },
  {
    // Node config files
    files: ['*.config.js', 'app.config.js'],
    languageOptions: { globals: { __dirname: 'readonly', require: 'readonly', module: 'writable' } },
  },
]);
