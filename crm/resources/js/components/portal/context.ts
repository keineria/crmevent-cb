import { PORTAL_TEXTS, portalDates, type Lang } from '@/lib/portal-texts';
import { createContext, useContext, useMemo } from 'react';

export const LangContext = createContext<Lang>('es');

export function usePortal() {
    const lang = useContext(LangContext);
    return useMemo(() => ({ lang, t: PORTAL_TEXTS[lang], dates: portalDates(lang) }), [lang]);
}
