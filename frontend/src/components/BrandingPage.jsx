import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { Sun, Moon, Palette, Check, Monitor, Droplet, RefreshCw, Save, Waves, StickyNote, Feather, Gem, Loader2, AlertCircle, Terminal, Sparkles } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { applyCustomThemeVars } from '../utils/themeContrast';
import { setThemeMode, getModePref, setModePref, isDarkMode, systemPrefersDark } from '../utils/themeMode';

const API_URL = '/api.php';

const DEFAULT_CUSTOM_COLORS = {
    '--color-primary': '#f05a3e',
    '--color-bg-main': '#f4f5f7',
    '--color-bg-card': '#ffffff',
    '--color-text-primary': '#111111'
};

// Palette-theme cards (color schemes only — no brand names in the UI).
// Tailwind scans source statically, so every dynamic-ish class (hover
// border, inactive chip tint) must live here as a full literal.
const PALETTE_THEMES = [
    // Twins of the green / neon cards above — same grid row order, so each
    // sits directly under its other half.
    { id: 'green-dark', icon: Droplet, labelKey: 'branding.greenDark', descKey: 'branding.greenDarkDesc', hoverClass: 'hover:border-[#3ccf86]', chipClass: 'bg-[#111c17] text-[#3ccf86]' },
    { id: 'neon-light', icon: Monitor, labelKey: 'branding.neonLight', descKey: 'branding.neonLightDesc', hoverClass: 'hover:border-[#4d8a0c]', chipClass: 'bg-[#eef1e6] text-[#4d8a0c]' },
    { id: 'cobalt', icon: Waves, labelKey: 'branding.cobalt', descKey: 'branding.cobaltDesc', hoverClass: 'hover:border-[#0070d1]', chipClass: 'bg-[#e3f0fc] text-[#0070d1]' },
    { id: 'cobalt-dark', icon: Waves, labelKey: 'branding.cobaltDark', descKey: 'branding.cobaltDarkDesc', hoverClass: 'hover:border-[#53b1ff]', chipClass: 'bg-[#0f1116] text-[#53b1ff]' },
    { id: 'canary', icon: StickyNote, labelKey: 'branding.canary', descKey: 'branding.canaryDesc', hoverClass: 'hover:border-[#1c1c1e]', chipClass: 'bg-[#fff4c4] text-[#1c1c1e]' },
    { id: 'canary-dark', icon: StickyNote, labelKey: 'branding.canaryDark', descKey: 'branding.canaryDarkDesc', hoverClass: 'hover:border-[#ffd02f]', chipClass: 'bg-[#26262a] text-[#ffd02f]' },
    { id: 'parchment', icon: Feather, labelKey: 'branding.parchment', descKey: 'branding.parchmentDesc', hoverClass: 'hover:border-[#cf4500]', chipClass: 'bg-[#fbeee6] text-[#cf4500]' },
    { id: 'parchment-dark', icon: Feather, labelKey: 'branding.parchmentDark', descKey: 'branding.parchmentDarkDesc', hoverClass: 'hover:border-[#f37338]', chipClass: 'bg-[#141413] text-[#f3f0ee]' },
    { id: 'indigo', icon: Gem, labelKey: 'branding.indigo', descKey: 'branding.indigoDesc', hoverClass: 'hover:border-[#5865f2]', chipClass: 'bg-[#e0e3ff] text-[#5865f2]' },
    { id: 'indigo-dark', icon: Gem, labelKey: 'branding.indigoDark', descKey: 'branding.indigoDarkDesc', hoverClass: 'hover:border-[#5865f2]', chipClass: 'bg-[#1e2353] text-[#5865f2]' },
    // Atmosphere themes rather than palette ports: they carry their own
    // background treatment (scanlines / drifting washes) in index.css.
    { id: 'terminal', icon: Terminal, labelKey: 'branding.terminal', descKey: 'branding.terminalDesc', hoverClass: 'hover:border-[#35f08a]', chipClass: 'bg-[#05070a] text-[#35f08a]' },
    { id: 'aurora', icon: Sparkles, labelKey: 'branding.aurora', descKey: 'branding.auroraDesc', hoverClass: 'hover:border-[#7dd3fc]', chipClass: 'bg-[#070b18] text-[#7dd3fc]' },
    { id: 'terminal-light', icon: Terminal, labelKey: 'branding.terminalLight', descKey: 'branding.terminalLightDesc', hoverClass: 'hover:border-[#0b7f43]', chipClass: 'bg-[#e3ece3] text-[#0b7f43]' },
    { id: 'aurora-light', icon: Sparkles, labelKey: 'branding.auroraLight', descKey: 'branding.auroraLightDesc', hoverClass: 'hover:border-[#0277b6]', chipClass: 'bg-[#e8eef8] text-[#0277b6]' },
];

const BrandingPage = () => {
    const { t } = useLanguage();
    const [mode, setMode] = useState('light');
    const [saved, setSaved] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [customColors, setCustomColors] = useState(DEFAULT_CUSTOM_COLORS);
    const [modePref, setModePrefState] = useState(() => getModePref());

    // Auto mode swaps the palette's half when the OS switches, and the navbar
    // toggle changes both: keep the highlighted card and the switch current.
    useEffect(() => {
        const sync = () => {
            setMode(localStorage.getItem('orbitra_mode') || 'light');
            setModePrefState(getModePref());
        };
        window.addEventListener('themeChanged', sync);
        window.addEventListener('storage', sync);
        return () => {
            window.removeEventListener('themeChanged', sync);
            window.removeEventListener('storage', sync);
        };
    }, []);

    useEffect(() => {
        const savedMode = localStorage.getItem('orbitra_mode') || 'light';
        setMode(savedMode);

        const savedColors = localStorage.getItem('orbitra_custom_colors');
        if (savedColors) {
            try {
                setCustomColors(JSON.parse(savedColors));
            } catch { /* a broken stored palette — keep the defaults */ }
        }
    }, []);

    const handleModeChange = (newMode) => {
        setMode(newMode);
        setThemeMode(newMode);
        // A card is an explicit pick, and it must stay what was clicked. In
        // auto mode a card of the other half than the system's would be
        // swapped straight back, so that pick switches to manual light/dark.
        // Custom has no halves and leaves the preference alone.
        if (newMode !== 'custom') {
            const wantDark = isDarkMode(newMode);
            const pref = getModePref();
            const keeps = pref === 'auto' ? wantDark === systemPrefersDark() : wantDark === (pref === 'dark');
            if (!keeps) {
                const nextPref = wantDark ? 'dark' : 'light';
                setModePref(nextPref);
                setModePrefState(nextPref);
            }
        }

        if (newMode === 'custom') {
            applyCustomThemeVars(customColors);
        }

        window.dispatchEvent(new Event('themeChanged'));
    };

    const handlePrefChange = (pref) => {
        setModePrefState(pref);
        if (setModePref(pref)) {
            setMode(localStorage.getItem('orbitra_mode') || 'light');
            window.dispatchEvent(new Event('themeChanged'));
        }
    };

    const handleColorChange = (key, value) => {
        const newColors = { ...customColors, [key]: value };
        setCustomColors(newColors);
        if (mode === 'custom') {
            applyCustomThemeVars(newColors);
        }
    };

    const resetCustomColors = () => {
        setCustomColors(DEFAULT_CUSTOM_COLORS);
        if (mode === 'custom') {
            applyCustomThemeVars(DEFAULT_CUSTOM_COLORS);
        }
    };

    const handleSave = async () => {
        setSaving(true);
        setError(null);

        try {
            if (mode === 'custom') {
                localStorage.setItem('orbitra_custom_colors', JSON.stringify(customColors));
            }

            await axios.post(`${API_URL}?action=save_settings`, {
                mode,
                custom_colors: mode === 'custom' ? customColors : null,
                theme: 'default'
            });

            setSaving(false);
            setSaved(true);
            setTimeout(() => setSaved(false), 2000);
            window.dispatchEvent(new Event('themeChanged'));
        } catch (err) {
            setSaving(false);
            setError(t('branding.saveError') || 'Failed to save settings. Please try again.');
            console.error('Failed to save settings:', err);

            // Auto-clear error after 3 seconds
            setTimeout(() => setError(null), 3000);
        }
    };

    const handleReset = () => {
        handleModeChange('light');
        handlePrefChange('auto');
    };

    return (
        <div className="space-y-6 fade-in">
            {/* Theme Toggle */}
            <div className="card shadow-sm p-6">
                <h3 className="text-lg font-semibold mb-4" style={{ color: 'var(--color-text-primary)' }}>{t('branding.themeTitle')}</h3>
                {/* Light / dark half of the chosen theme: auto follows the OS. */}
                <div className="mb-5">
                    <div className="inline-flex rounded-xl p-1 gap-1" style={{ backgroundColor: 'var(--color-bg-soft)' }} role="radiogroup" aria-label={t('branding.modePrefTitle')}>
                        {[
                            { id: 'auto', icon: Monitor, label: t('branding.modeAuto') },
                            { id: 'light', icon: Sun, label: t('branding.modeLight') },
                            { id: 'dark', icon: Moon, label: t('branding.modeDark') },
                        ].map(({ id, icon: Icon, label }) => (
                            <button
                                key={id}
                                type="button"
                                role="radio"
                                aria-checked={modePref === id}
                                onClick={() => handlePrefChange(id)}
                                className={`flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-all ${modePref === id ? 'bg-[var(--color-bg-card)] shadow-sm text-[var(--color-text-primary)]' : 'text-[var(--color-text-muted)] hover:text-[var(--color-text-primary)]'}`}
                            >
                                <Icon size={16} />
                                {label}
                            </button>
                        ))}
                    </div>
                    <p className="text-xs mt-2" style={{ color: 'var(--color-text-muted)' }}>
                        {mode === 'custom' ? t('branding.modeCustomHint') : modePref === 'auto' ? t('branding.modeAutoHint') : t('branding.modeManualHint')}
                    </p>
                </div>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div
                        onClick={() => handleModeChange('light')}
                        className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 ${mode === 'light' ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : 'border-[var(--color-border)] hover:border-gray-300'
                            }`}
                        style={mode !== 'light' ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                    >
                        <div className={`p-2 rounded-full ${mode === 'light' ? 'bg-[var(--color-primary)] text-white' : 'bg-[var(--color-bg-soft)] text-[var(--color-text-secondary)]'}`}>
                            <Sun size={20} />
                        </div>
                        <div>
                            <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('branding.light')}</p>
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('branding.lightDesc')}</p>
                        </div>
                    </div>
                    <div
                        onClick={() => handleModeChange('dark')}
                        className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 ${mode === 'dark' ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : 'border-[var(--color-border)] hover:border-gray-600'
                            }`}
                        style={mode !== 'dark' ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                    >
                        <div className={`p-2 rounded-full ${mode === 'dark' ? 'bg-[var(--color-primary)] text-white' : 'bg-gray-800 text-gray-400'}`}>
                            <Moon size={20} />
                        </div>
                        <div>
                            <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('branding.dark')}</p>
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('branding.darkDesc')}</p>
                        </div>
                    </div>
                    <div
                        onClick={() => handleModeChange('green')}
                        className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 ${mode === 'green' ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : 'border-[var(--color-border)] hover:border-green-600'
                            }`}
                        style={mode !== 'green' ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                    >
                        <div className={`p-2 rounded-full ${mode === 'green' ? 'bg-[var(--color-primary)] text-white' : 'bg-green-100 text-green-600'}`}>
                            <Droplet size={20} />
                        </div>
                        <div>
                            <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('branding.green')}</p>
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('branding.greenDesc')}</p>
                        </div>
                    </div>
                    <div
                        onClick={() => handleModeChange('neon')}
                        className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 ${mode === 'neon' ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : 'border-[var(--color-border)] hover:border-[#a3e635]'
                            }`}
                        style={mode !== 'neon' ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                    >
                        <div className={`p-2 rounded-full ${mode === 'neon' ? 'bg-[var(--color-primary)] text-black' : 'bg-gray-800 text-[#a3e635]'}`}>
                            <Monitor size={20} />
                        </div>
                        <div>
                            <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('branding.neon')}</p>
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('branding.neonDesc')}</p>
                        </div>
                    </div>
                    {PALETTE_THEMES.map((bt) => {
                        const BrandIcon = bt.icon;
                        return (
                            <div
                                key={bt.id}
                                onClick={() => handleModeChange(bt.id)}
                                className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 ${mode === bt.id ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : `border-[var(--color-border)] ${bt.hoverClass}`
                                    }`}
                                style={mode !== bt.id ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                            >
                                <div className={`p-2 rounded-full ${mode === bt.id ? 'bg-[var(--color-primary)] text-[var(--color-text-inverse)]' : bt.chipClass}`}>
                                    <BrandIcon size={20} />
                                </div>
                                <div>
                                    <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t(bt.labelKey)}</p>
                                    <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t(bt.descKey)}</p>
                                </div>
                            </div>
                        );
                    })}
                    <div
                        onClick={() => handleModeChange('custom')}
                        className={`border-2 rounded-xl p-4 cursor-pointer transition-all flex items-center gap-3 md:col-span-2 ${mode === 'custom' ? 'border-[var(--color-primary)] bg-[var(--color-primary-light)]' : 'border-[var(--color-border)] hover:border-blue-500'
                            }`}
                        style={mode !== 'custom' ? { backgroundColor: 'var(--color-bg-card)' } : {}}
                    >
                        <div className={`p-2 rounded-full ${mode === 'custom' ? 'bg-[var(--color-primary)] text-white' : 'bg-[var(--color-bg-soft)] text-[var(--color-primary)]'}`}>
                            <Palette size={20} />
                        </div>
                        <div>
                            <p className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('branding.custom') || 'Custom Theme'}</p>
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('branding.customDesc') || 'Customize colors to match your brand exactly.'}</p>
                        </div>
                    </div>
                </div>
            </div>

            {/* Custom Colors Editor */}
            {mode === 'custom' && (
                <div className="card shadow-sm p-6 fade-in border-t-4 border-[var(--color-primary)]">
                    <div className="flex justify-between items-center mb-6">
                        <div>
                            <h3 className="text-lg font-bold" style={{ color: 'var(--color-text-primary)' }}>{t('branding.customColorsTitle') || 'Custom Color Palette'}</h3>
                            <p className="text-sm mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('branding.customColorsDesc') || 'Click on the color circles to pick your brand colors.'}</p>
                        </div>
                        <button onClick={resetCustomColors} className="text-sm flex items-center gap-2 px-3 py-1.5 rounded-lg bg-[var(--color-bg-soft)] text-[var(--color-text-secondary)] hover:bg-[var(--color-bg-hover)] hover:text-[var(--color-text-primary)] transition">
                            <RefreshCw size={14} />
                            {t('branding.resetColors') || 'Reset Colors'}
                        </button>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        {/* Primary Accent */}
                        <div className="flex items-center gap-3 p-4 bg-[var(--color-bg-soft)] rounded-xl border border-[var(--color-border)] hover:border-[var(--color-primary)] transition-colors group">
                            <div className="relative w-12 h-12 rounded-full overflow-hidden border-4 border-white dark:border-gray-800 shadow-md shrink-0">
                                <input
                                    type="color"
                                    className="absolute -top-4 -left-4 w-24 h-24 cursor-pointer"
                                    value={customColors['--color-primary']}
                                    onChange={(e) => handleColorChange('--color-primary', e.target.value)}
                                />
                            </div>
                            <div className="flex flex-col">
                                <span className="text-sm font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('branding.primaryAccent') || 'Primary Accent'}</span>
                                <span className="text-xs uppercase font-mono mt-0.5" style={{ color: 'var(--color-text-muted)' }}>{customColors['--color-primary']}</span>
                            </div>
                        </div>

                        {/* Main Background */}
                        <div className="flex items-center gap-3 p-4 bg-[var(--color-bg-soft)] rounded-xl border border-[var(--color-border)] hover:border-[var(--color-primary)] transition-colors group">
                            <div className="relative w-12 h-12 rounded-full overflow-hidden border-4 border-white dark:border-gray-800 shadow-md shrink-0">
                                <input
                                    type="color"
                                    className="absolute -top-4 -left-4 w-24 h-24 cursor-pointer"
                                    value={customColors['--color-bg-main']}
                                    onChange={(e) => handleColorChange('--color-bg-main', e.target.value)}
                                />
                            </div>
                            <div className="flex flex-col">
                                <span className="text-sm font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('branding.mainBg') || 'Main Background'}</span>
                                <span className="text-xs uppercase font-mono mt-0.5" style={{ color: 'var(--color-text-muted)' }}>{customColors['--color-bg-main']}</span>
                            </div>
                        </div>

                        {/* Card Background */}
                        <div className="flex items-center gap-3 p-4 bg-[var(--color-bg-soft)] rounded-xl border border-[var(--color-border)] hover:border-[var(--color-primary)] transition-colors group">
                            <div className="relative w-12 h-12 rounded-full overflow-hidden border-4 border-white dark:border-gray-800 shadow-md shrink-0">
                                <input
                                    type="color"
                                    className="absolute -top-4 -left-4 w-24 h-24 cursor-pointer"
                                    value={customColors['--color-bg-card']}
                                    onChange={(e) => handleColorChange('--color-bg-card', e.target.value)}
                                />
                            </div>
                            <div className="flex flex-col">
                                <span className="text-sm font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('branding.cardBg') || 'Card Background'}</span>
                                <span className="text-xs uppercase font-mono mt-0.5" style={{ color: 'var(--color-text-muted)' }}>{customColors['--color-bg-card']}</span>
                            </div>
                        </div>

                        {/* Primary Text */}
                        <div className="flex items-center gap-3 p-4 bg-[var(--color-bg-soft)] rounded-xl border border-[var(--color-border)] hover:border-[var(--color-primary)] transition-colors group">
                            <div className="relative w-12 h-12 rounded-full overflow-hidden border-4 border-white dark:border-gray-800 shadow-md shrink-0">
                                <input
                                    type="color"
                                    className="absolute -top-4 -left-4 w-24 h-24 cursor-pointer"
                                    value={customColors['--color-text-primary']}
                                    onChange={(e) => handleColorChange('--color-text-primary', e.target.value)}
                                />
                            </div>
                            <div className="flex flex-col">
                                <span className="text-sm font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('branding.textPrimary') || 'Primary Text'}</span>
                                <span className="text-xs uppercase font-mono mt-0.5" style={{ color: 'var(--color-text-muted)' }}>{customColors['--color-text-primary']}</span>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Preview */}
            <div className="card p-6">
                <h3 className="text-lg font-semibold mb-4">{t('branding.preview')}</h3>
                <div
                    className="rounded-lg p-6 border"
                    style={{
                        backgroundColor: 'var(--color-bg-card)',
                        borderColor: 'var(--color-border)'
                    }}
                >
                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <h4 className="font-medium mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('branding.buttons')}</h4>
                            <div className="flex gap-2">
                                <button className="btn-primary">Primary</button>
                                <button className="btn-secondary">Secondary</button>
                            </div>
                        </div>
                        <div>
                            <h4 className="font-medium mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('branding.badges')}</h4>
                            <div className="flex gap-2">
                                <span className="badge badge-success">Success</span>
                                <span className="badge badge-warning">Warning</span>
                                <span className="badge badge-danger">Danger</span>
                            </div>
                        </div>
                        <div>
                            <h4 className="font-medium mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('branding.forms')}</h4>
                            <input type="text" placeholder="Input example" className="w-full" />
                        </div>
                        <div>
                            <h4 className="font-medium mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('branding.links')}</h4>
                            <a href="#">{t('branding.linkExample')}</a>
                        </div>
                    </div>
                </div>
            </div>

            {/* Actions */}
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3">
                <button
                    onClick={handleReset}
                    className="flex items-center gap-2 px-4 py-2 border rounded hover:bg-[var(--color-bg-hover)] transition-colors"
                    disabled={saving}
                >
                    <RefreshCw size={18} />
                    {t('branding.reset')}
                </button>

                <div className="flex flex-col items-end gap-2 w-full sm:w-auto">
                    <button
                        onClick={handleSave}
                        disabled={saving}
                        className={`flex items-center justify-center gap-2 px-6 py-2 rounded text-white transition-all min-w-[140px] ${
                            saved
                                ? 'bg-green-500 hover:bg-green-600'
                                : saving
                                    ? 'bg-[var(--color-primary)] opacity-75 cursor-not-allowed'
                                    : 'btn-primary hover:shadow-md'
                        }`}
                    >
                        {saving ? (
                            <>
                                <Loader2 size={18} className="animate-spin" />
                                {t('branding.saving') || 'Saving...'}
                            </>
                        ) : saved ? (
                            <>
                                <Check size={18} />
                                {t('branding.saved') || 'Saved!'}
                            </>
                        ) : (
                            <>
                                <Save size={18} />
                                {t('branding.saveSettings')}
                            </>
                        )}
                    </button>

                    {/* Error notification */}
                    {error && (
                        <div className="flex items-center gap-2 text-red-500 text-sm animate-fade-in">
                            <AlertCircle size={16} />
                            <span>{error}</span>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
};

export default BrandingPage;