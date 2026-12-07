import { create } from 'zustand';

import { getAuthToken } from '../api/client';
import {
  BIOMETRIC_LOCK_IDLE_MS,
  biometricLockSupportedOnPlatform,
  isBiometricLockEnabled,
  setBiometricLockEnabled,
} from '../lib/biometricLock';

type AppLockState = {
  ready: boolean;
  enabled: boolean;
  locked: boolean;
  /** Hydrate preference + decide cold-start lock. */
  hydrate: () => Promise<void>;
  /** Preference only — does not lock the open session. */
  setEnabled: (enabled: boolean) => Promise<void>;
  lockIfNeeded: () => Promise<void>;
  unlock: () => void;
  /** Call when the Sanctum token disappears (sign out / delete). Clears the preference too. */
  onSignedOut: () => void;
  noteBackgrounded: () => void;
  noteBecameActive: () => Promise<void>;
};

let backgroundedAt: number | null = null;

export const useAppLock = create<AppLockState>((set, get) => ({
  ready: false,
  enabled: false,
  locked: false,

  hydrate: async () => {
    if (!biometricLockSupportedOnPlatform()) {
      set({ ready: true, enabled: false, locked: false });
      return;
    }

    const enabled = await isBiometricLockEnabled();
    const token = await getAuthToken();
    set({
      ready: true,
      enabled,
      locked: enabled && !!token,
    });
  },

  setEnabled: async (enabled) => {
    await setBiometricLockEnabled(enabled);
    set({ enabled });
    if (!enabled) set({ locked: false });
  },

  lockIfNeeded: async () => {
    const enabled = get().enabled || (await isBiometricLockEnabled());
    const token = await getAuthToken();
    if (enabled && token && biometricLockSupportedOnPlatform()) {
      set({ enabled: true, locked: true });
    }
  },

  unlock: () => set({ locked: false }),

  onSignedOut: () => {
    /* The lock belongs to the session that turned it on. */
    set({ locked: false, enabled: false });
    void setBiometricLockEnabled(false).catch(() => undefined);
  },

  noteBackgrounded: () => {
    backgroundedAt = Date.now();
  },

  noteBecameActive: async () => {
    const away = backgroundedAt;
    backgroundedAt = null;
    if (away === null) return;
    if (Date.now() - away < BIOMETRIC_LOCK_IDLE_MS) return;
    await get().lockIfNeeded();
  },
}));
