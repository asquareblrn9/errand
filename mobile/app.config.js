// Extends app.json. Adds the Firebase config for Android push (FCM) only
// when google-services.json is present, so builds without it still work
// (they just can't receive push). Download it from the Firebase console:
// Project settings → Your apps → Android app "ng.errandboy.app".
const fs = require('fs');
const path = require('path');

module.exports = ({ config }) => {
  const googleServicesFile = './google-services.json';
  const hasFirebase = fs.existsSync(path.join(__dirname, googleServicesFile));

  return {
    ...config,
    android: {
      ...config.android,
      ...(hasFirebase ? { googleServicesFile } : {}),
    },
  };
};
