import { useEffect, useState } from 'react';

export type Appearance = 'light' | 'dark' | 'system';

/** Tema bawaan aplikasi: terang. Pilihan pengguna disimpan per perangkat. */
export const DEFAULT_APPEARANCE: Appearance = 'light';

const prefersDark = () => window.matchMedia('(prefers-color-scheme: dark)').matches;

const read = (): Appearance => {
    try {
        const v = localStorage.getItem('appearance');
        return v === 'light' || v === 'dark' || v === 'system' ? v : DEFAULT_APPEARANCE;
    } catch {
        return DEFAULT_APPEARANCE;
    }
};

const applyTheme = (appearance: Appearance) => {
    const isDark = appearance === 'dark' || (appearance === 'system' && prefersDark());
    document.documentElement.classList.toggle('dark', isDark);
    document.documentElement.style.colorScheme = isDark ? 'dark' : 'light';
};

const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');

const handleSystemThemeChange = () => applyTheme(read());

export function initializeTheme() {
    applyTheme(read());
    // aplikasi kasir (desktop/Android): samakan warna jendela dengan tema tersimpan
    window.martDesktop?.setTheme?.(read());
    mediaQuery.addEventListener('change', handleSystemThemeChange);
}

export function useAppearance() {
    const [appearance, setAppearance] = useState<Appearance>(read);

    const updateAppearance = (mode: Appearance) => {
        setAppearance(mode);
        try {
            localStorage.setItem('appearance', mode);
        } catch {
            /* penyimpanan lokal tidak tersedia */
        }
        applyTheme(mode);
        window.dispatchEvent(new CustomEvent('appearance-change', { detail: mode }));
        // aplikasi desktop: samakan tema layar pengaturan & layar offline
        window.martDesktop?.setTheme?.(mode);
    };

    useEffect(() => {
        const sync = (e: Event) => setAppearance((e as CustomEvent<Appearance>).detail);
        window.addEventListener('appearance-change', sync);
        return () => window.removeEventListener('appearance-change', sync);
    }, []);

    return { appearance, updateAppearance };
}
