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
    plugins: {
        SystemBars: {
            // The page runs edge to edge; the screens pad themselves with env(safe-area-inset-*) (resources/css/app.css).
            // LIGHT = dark clock and icons over the app's white header, whatever the phone's own theme.
            style: 'LIGHT',
            initialViewportFitValueHint: 'cover',
        },
    },
};

export default config;
