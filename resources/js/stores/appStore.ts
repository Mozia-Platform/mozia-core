import { create } from 'zustand';
import type { MoziaApp } from '@/types';

type AppState = {
    currentApp: MoziaApp | null;
    setCurrentApp: (app: MoziaApp | null) => void;
};

export const useAppStore = create<AppState>((set) => ({
    currentApp: null,
    setCurrentApp: (app) => set({ currentApp: app }),
}));
