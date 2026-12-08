const {
    withInfoPlist,
    withAndroidManifest,
    withDangerousMod,
} = require('expo/config-plugins');
const fs = require('fs');
const path = require('path');

const UPI_QUERY_SCHEMES = [
    'tez',
    'phonepe',
    'paytmmp',
    'bhim',
    'upi',
    'credpay',
    'gpay',
    'amazonpay',
];

const UPI_ANDROID_PACKAGES = [
    'com.google.android.apps.nbu.paisa.user',
    'com.phonepe.app',
    'net.one97.paytm',
    'in.org.npci.upiapp',
    'in.amazon.mShop.android.shopping',
    'com.dreamplug.androidapp',
];

const CASHFREE_PROGUARD_RULES = `
# MalonStays Cashfree PG SDK Proguard / R8 Rules
-keepclassmembers class * {
    @android.webkit.JavascriptInterface <methods>;
}
-keepattributes JavascriptInterface
-keepattributes *Annotation*
-dontwarn com.cashfree.**
-keep class com.cashfree.** { *; }
-keep interface com.cashfree.** { *; }
`;

function withCashfreeIosSchemes(config) {
    return withInfoPlist(config, (modConfig) => {
        const existing = Array.isArray(
            modConfig.modResults.LSApplicationQueriesSchemes,
        )
            ? modConfig.modResults.LSApplicationQueriesSchemes
            : [];
        const merged = Array.from(new Set([...existing, ...UPI_QUERY_SCHEMES]));
        modConfig.modResults.LSApplicationQueriesSchemes = merged;
        return modConfig;
    });
}

function withCashfreeAndroidQueries(config) {
    return withAndroidManifest(config, (modConfig) => {
        const manifest = modConfig.modResults.manifest;
        if (!Array.isArray(manifest.queries)) {
            manifest.queries = [];
        }
        const queryBlock = manifest.queries[0] || {};
        const existingPackages = Array.isArray(queryBlock.package)
            ? queryBlock.package
            : [];
        const existingNames = new Set(
            existingPackages.map((entry) => entry?.$?.['android:name']),
        );
        for (const pkg of UPI_ANDROID_PACKAGES) {
            if (!existingNames.has(pkg)) {
                existingPackages.push({ $: { 'android:name': pkg } });
            }
        }
        queryBlock.package = existingPackages;
        manifest.queries[0] = queryBlock;
        return modConfig;
    });
}

function withCashfreeAndroidProguard(config) {
    return withDangerousMod(config, [
        'android',
        async (modConfig) => {
            const proguardPath = path.join(
                modConfig.modRequest.platformProjectRoot,
                'app',
                'proguard-rules.pro',
            );
            if (fs.existsSync(proguardPath)) {
                const current = fs.readFileSync(proguardPath, 'utf8');
                if (!current.includes('com.cashfree.**')) {
                    fs.writeFileSync(
                        proguardPath,
                        `${current}\n${CASHFREE_PROGUARD_RULES.trim()}\n`,
                        'utf8',
                    );
                }
            }
            return modConfig;
        },
    ]);
}

module.exports = function withCashfreeConfig(config) {
    config = withCashfreeIosSchemes(config);
    config = withCashfreeAndroidQueries(config);
    config = withCashfreeAndroidProguard(config);
    return config;
};
