const { createHash } = require('node:crypto');
const { getDefaultConfig } = require('expo/metro-config');

const config = getDefaultConfig(__dirname);
const target = createHash('sha256')
    .update(
        JSON.stringify([
            process.env.EXPO_PUBLIC_ENVIRONMENT,
            process.env.EXPO_PUBLIC_API_URL,
        ]),
    )
    .digest('hex');

config.cacheVersion = `${config.cacheVersion ?? 'malon'}-${target}`;

module.exports = config;
