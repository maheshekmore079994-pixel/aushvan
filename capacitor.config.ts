import type { CapacitorConfig } from '@capacitor/cli';

// The Android app is the browser build served from inside the APK (https://localhost) and talking to the
// live server with a bearer token (resources/js/lib/nativeAuth.ts). No local database, no offline sync.
const config: CapacitorConfig = {
    appId: 'com.trimora.aushvan',
    appName: 'AUSHVAN',
    webDir: 'mobile/www',
    android: {
        path: 'mobile/android',
        allowMixedContent: false,
    },
    server: {
        androidScheme: 'https',
        cleartext: false,
    },
};

export default config;
