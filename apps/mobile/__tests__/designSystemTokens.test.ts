import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { describe, it } from 'node:test';
import {
    BorderRadius,
    DarkSemanticTheme,
    LightSemanticTheme,
    MalonPalette,
    Typography,
} from '../src/theme/tokens.ts';

function parseRgb(color: string): [number, number, number] {
    const clean = color.trim();
    if (clean.startsWith('#')) {
        const hex = clean.slice(1);
        return [
            parseInt(hex.slice(0, 2), 16),
            parseInt(hex.slice(2, 4), 16),
            parseInt(hex.slice(4, 6), 16),
        ];
    }
    throw new Error(`Unsupported solid color token: ${color}`);
}

function relativeLuminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((channel) => {
        const srgb = channel / 255;
        return srgb <= 0.03928
            ? srgb / 12.92
            : Math.pow((srgb + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(foregroundHex: string, backgroundHex: string): number {
    const lumFg = relativeLuminance(parseRgb(foregroundHex));
    const lumBg = relativeLuminance(parseRgb(backgroundHex));
    const lighter = Math.max(lumFg, lumBg);
    const darker = Math.min(lumFg, lumBg);
    return (lighter + 0.05) / (darker + 0.05);
}

function compositeRgbaOverHex(rgba: string, backdropHex: string): string {
    const match = rgba.match(
        /rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*(?:,\s*([\d.]+))?\s*\)/i,
    );
    if (!match) {
        return rgba;
    }
    const [r, g, b] = [Number(match[1]), Number(match[2]), Number(match[3])];
    const alpha = match[4] !== undefined ? Number(match[4]) : 1;
    const [br, bg, bb] = parseRgb(backdropHex);
    const comp = [
        Math.round(r * alpha + br * (1 - alpha)),
        Math.round(g * alpha + bg * (1 - alpha)),
        Math.round(b * alpha + bb * (1 - alpha)),
    ];
    return `#${comp.map((c) => c.toString(16).padStart(2, '0')).join('')}`;
}

function collectSourceFiles(dir: string): string[] {
    const results: string[] = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const fullPath = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            results.push(...collectSourceFiles(fullPath));
        } else if (entry.name.endsWith('.ts') || entry.name.endsWith('.tsx')) {
            results.push(fullPath);
        }
    }
    return results;
}

describe('MALON-02 Mobile Design System & Accessibility Verification', () => {
    it('locks the 6 canonical MalonStays brand palette hexes, font families, and radius scale', () => {
        assert.equal(MalonPalette.ivory.toUpperCase(), '#F9F6F1');
        assert.equal(MalonPalette.sand.toUpperCase(), '#E6D8C9');
        assert.equal(MalonPalette.taupe.toUpperCase(), '#C5B6A6');
        assert.equal(MalonPalette.stone.toUpperCase(), '#9A8B7D');
        assert.equal(MalonPalette.charcoal.toUpperCase(), '#2E2A26');
        assert.equal(MalonPalette.sage.toUpperCase(), '#7A8166');

        assert.equal(Typography.fontFamily.heading, 'Manrope-Bold');
        assert.equal(Typography.fontFamily.body, 'Manrope-Regular');
        assert.equal(Typography.fontFamily.secondary, 'Poppins-SemiBold');
        assert.equal(Typography.fontFamily.secondaryBold, 'Poppins-Bold');
        assert.deepEqual(Typography.fontVariant.tabular, ['tabular-nums']);

        assert.equal(BorderRadius.md, 12);
        assert.equal(BorderRadius.card, 16);
        assert.equal(BorderRadius.xl, 20);
        assert.equal(BorderRadius.hero, 24);
    });

    it('satisfies WCAG 2.2 AA contrast ratios across LightSemanticTheme pairs', () => {
        const lightPairs: Array<[string, string, string, number]> = [
            [
                'textPrimary on background',
                LightSemanticTheme.textPrimary,
                LightSemanticTheme.background,
                4.5,
            ],
            [
                'textSecondary on background',
                LightSemanticTheme.textSecondary,
                LightSemanticTheme.background,
                4.5,
            ],
            [
                'textPrimary on surface',
                LightSemanticTheme.textPrimary,
                LightSemanticTheme.surface,
                4.5,
            ],
            [
                'textPrimary on inputBg',
                LightSemanticTheme.textPrimary,
                LightSemanticTheme.inputBg,
                4.5,
            ],
            [
                'primaryActionText on primaryAction',
                LightSemanticTheme.primaryActionText,
                LightSemanticTheme.primaryAction,
                4.5,
            ],
            [
                'secondaryActionText on secondaryAction',
                LightSemanticTheme.secondaryActionText,
                LightSemanticTheme.secondaryAction,
                4.5,
            ],
            [
                'selectedText on selectedBg',
                LightSemanticTheme.selectedText,
                LightSemanticTheme.selectedBg,
                4.5,
            ],
            [
                'tabBarActive on tabBarBg',
                LightSemanticTheme.tabBarActive,
                LightSemanticTheme.tabBarBg,
                4.5,
            ],
            [
                'tabBarInactive on tabBarBg',
                LightSemanticTheme.tabBarInactive,
                LightSemanticTheme.tabBarBg,
                4.5,
            ],
            [
                'successFg on successBg',
                LightSemanticTheme.successFg,
                LightSemanticTheme.successBg,
                4.5,
            ],
            [
                'warningFg on warningBg',
                LightSemanticTheme.warningFg,
                LightSemanticTheme.warningBg,
                4.5,
            ],
            [
                'errorFg on errorBg',
                LightSemanticTheme.errorFg,
                LightSemanticTheme.errorBg,
                4.5,
            ],
            [
                'infoFg on infoBg',
                LightSemanticTheme.infoFg,
                LightSemanticTheme.infoBg,
                4.5,
            ],
        ];

        for (const [label, fg, bg, minRatio] of lightPairs) {
            const ratio = contrastRatio(fg, bg);
            assert.ok(
                ratio >= minRatio,
                `Light theme "${label}" contrast ${ratio.toFixed(2)}:1 < ${minRatio}:1`,
            );
        }
    });

    it('satisfies WCAG 2.2 AA contrast ratios across DarkSemanticTheme pairs', () => {
        const darkSelectedBg = compositeRgbaOverHex(
            DarkSemanticTheme.selectedBg,
            DarkSemanticTheme.background,
        );
        const darkSuccessBg = compositeRgbaOverHex(
            DarkSemanticTheme.successBg,
            DarkSemanticTheme.surface,
        );
        const darkWarningBg = compositeRgbaOverHex(
            DarkSemanticTheme.warningBg,
            DarkSemanticTheme.surface,
        );
        const darkErrorBg = compositeRgbaOverHex(
            DarkSemanticTheme.errorBg,
            DarkSemanticTheme.surface,
        );
        const darkInfoBg = compositeRgbaOverHex(
            DarkSemanticTheme.infoBg,
            DarkSemanticTheme.surface,
        );

        const darkPairs: Array<[string, string, string, number]> = [
            [
                'textPrimary on background',
                DarkSemanticTheme.textPrimary,
                DarkSemanticTheme.background,
                4.5,
            ],
            [
                'textSecondary on background',
                DarkSemanticTheme.textSecondary,
                DarkSemanticTheme.background,
                4.5,
            ],
            [
                'textPrimary on surface',
                DarkSemanticTheme.textPrimary,
                DarkSemanticTheme.surface,
                4.5,
            ],
            [
                'textSecondary on surface',
                DarkSemanticTheme.textSecondary,
                DarkSemanticTheme.surface,
                4.5,
            ],
            [
                'textSecondary on surfaceElevated',
                DarkSemanticTheme.textSecondary,
                DarkSemanticTheme.surfaceElevated,
                4.5,
            ],
            [
                'textPrimary on inputBg',
                DarkSemanticTheme.textPrimary,
                DarkSemanticTheme.inputBg,
                4.5,
            ],
            [
                'primaryActionText on primaryAction',
                DarkSemanticTheme.primaryActionText,
                DarkSemanticTheme.primaryAction,
                4.5,
            ],
            [
                'secondaryActionText on secondaryAction',
                DarkSemanticTheme.secondaryActionText,
                DarkSemanticTheme.secondaryAction,
                4.5,
            ],
            [
                'selectedText on selectedBg (composited)',
                DarkSemanticTheme.selectedText,
                darkSelectedBg,
                4.5,
            ],
            [
                'tabBarActive on tabBarBg',
                DarkSemanticTheme.tabBarActive,
                DarkSemanticTheme.tabBarBg,
                4.5,
            ],
            [
                'tabBarInactive on tabBarBg',
                DarkSemanticTheme.tabBarInactive,
                DarkSemanticTheme.tabBarBg,
                4.5,
            ],
            [
                'successFg on successBg (composited)',
                DarkSemanticTheme.successFg,
                darkSuccessBg,
                4.5,
            ],
            [
                'warningFg on warningBg (composited)',
                DarkSemanticTheme.warningFg,
                darkWarningBg,
                4.5,
            ],
            [
                'errorFg on errorBg (composited)',
                DarkSemanticTheme.errorFg,
                darkErrorBg,
                4.5,
            ],
            [
                'infoFg on infoBg (composited)',
                DarkSemanticTheme.infoFg,
                darkInfoBg,
                4.5,
            ],
        ];

        for (const [label, fg, bg, minRatio] of darkPairs) {
            const ratio = contrastRatio(fg, bg);
            assert.ok(
                ratio >= minRatio,
                `Dark theme "${label}" contrast ${ratio.toFixed(2)}:1 < ${minRatio}:1`,
            );
        }
    });

    it('eliminates all discontinued legacy and non-brand purple hexes across mobile app & src', () => {
        const bannedPatterns = [
            /#442F41/i,
            /#FF7A67/i,
            /#FFB6A3/i,
            /#FFF4EE/i,
            /#8B6B82/i,
            /#E6E0DB/i,
            /#2B1B29/i,
            /#362234/i,
            /#160E15/i,
            /#3A2438/i,
            /#7C3AED/i,
            /#4338CA/i,
            /#6D28D9/i,
            /#FAF5FF/i,
            /#E9D5FF/i,
            /#EDE9FE/i,
            /#E0E7FF/i,
            /#EEF2FF/i,
            /rgba\(\s*74\s*,\s*21\s*,\s*75/i,
        ];

        const mobileRoot = path.resolve(import.meta.dirname, '..');
        const files = [
            ...collectSourceFiles(path.join(mobileRoot, 'app')),
            ...collectSourceFiles(path.join(mobileRoot, 'src')),
        ];

        assert.ok(files.length > 50);

        for (const file of files) {
            const content = fs.readFileSync(file, 'utf8');
            for (const pattern of bannedPatterns) {
                assert.equal(
                    pattern.test(content),
                    false,
                    `Banned pattern ${pattern} found in ${path.relative(mobileRoot, file)}`,
                );
            }
        }
    });

    it('bundles approved Manrope & Poppins fonts, official artwork assets, and isolated app.json metadata', () => {
        const mobileRoot = path.resolve(import.meta.dirname, '..');
        const fontsDir = path.join(mobileRoot, 'assets', 'fonts');
        const expectedFonts = [
            'Manrope-400.ttf',
            'Manrope-500.ttf',
            'Manrope-600.ttf',
            'Manrope-700.ttf',
            'Manrope-800.ttf',
            'Poppins-400.ttf',
            'Poppins-500.ttf',
            'Poppins-600.ttf',
            'Poppins-700.ttf',
            'OFL-Manrope.txt',
            'OFL-Poppins.txt',
        ];
        for (const fontFile of expectedFonts) {
            const fullPath = path.join(fontsDir, fontFile);
            assert.equal(fs.existsSync(fullPath), true, `Missing mobile font asset: ${fontFile}`);
            assert.ok(fs.statSync(fullPath).size > 1000);
        }

        const fontFilesOnDisk = fs.readdirSync(fontsDir);
        for (const fileName of fontFilesOnDisk) {
            assert.equal(/montserrat|nunito/i.test(fileName), false, `Obsolete font still present: ${fileName}`);
        }

        const requiredBrandFiles = [
            'assets/brand/logo-primary.png',
            'assets/brand/logo-light.png',
            'assets/brand/logo-dark.png',
            'assets/brand/symbol-light.png',
            'assets/brand/symbol-dark.png',
            'assets/brand/app-icon-light.png',
            'assets/brand/app-icon-dark.png',
            'assets/icon.png',
            'assets/icon-dark.png',
            'assets/adaptive-icon.png',
            'assets/adaptive-icon-monochrome.png',
            'assets/splash-icon.png',
            'assets/splash-icon-dark.png',
            'assets/notification-icon.png',
            'assets/favicon.png',
        ];
        for (const relPath of requiredBrandFiles) {
            const fullPath = path.join(mobileRoot, relPath);
            assert.equal(fs.existsSync(fullPath), true, `Missing mobile image asset: ${relPath}`);
            assert.ok(fs.statSync(fullPath).size > 200);
        }

        const appJson = JSON.parse(fs.readFileSync(path.join(mobileRoot, 'app.json'), 'utf8'));
        assert.equal(appJson.expo.name, 'MalonStays');
        assert.equal(appJson.expo.scheme, 'malonstays');
        assert.equal(appJson.expo.ios.bundleIdentifier, 'com.malonstays.app.dev');
        assert.equal(appJson.expo.android.package, 'com.malonstays.app.dev');
        assert.equal(appJson.expo.splash.backgroundColor, '#F9F6F1');
        assert.equal(appJson.expo.splash.dark.backgroundColor, '#2E2A26');
        assert.equal(appJson.expo.android.adaptiveIcon.backgroundColor, '#F9F6F1');
    });
});
