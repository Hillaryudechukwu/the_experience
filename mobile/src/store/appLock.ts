import { AppState } from 'react-native';
import { create } from 'zustand';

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
  /**
   * Re-reading the preference after a background launch or failed hydrate.
   * The gate covers the app meanwhile, but keeps the lock screen mounted —
   * unmounting it would fire a second Face ID prompt.
   */
  checking: boolean;
  /** App is inactive/backgrounded (app switcher, Control Centre). */
  away: boolean;
  setAway: (away: boolean) => void;
  /** Hydrate preference + decide cold-start lock. Never rejects. */
  hydrate: () => Promise<void>;
  /** Preference only — does not lock the open session. */
  setEnabled: (enabled: boolean) => Promise<void>;
  unlock: () => void;
  /** Call when the Sanctum token disappears (sign out / delete). Clears the preference too. */
  onSignedOut: () => void;
  noteBackgrounded: () => void;
  /**
   * Call on 'active'. Any lock it decides is set before it returns, so the
   * caller can drop its privacy cover in the same render without a flash.
   */
  noteBecameActive: () => void;
};

let backgroundedAt: number | null = null;

/*
 * Set when the last hydrate could not be trusted: it failed, or it ran while
 * the app was launched in the background (push after a reboot, before first
 * unlock), when iOS may refuse to read storage. The first 'active' re-asks.
 */
let recheckOnActive = false;

/*
 * The preference alone decides. Sign out and account deletion clear it, so
 * "enabled" already means a signed-in traveller turned it on — no token read,
 * which could fail or lag, stands between resuming and locking.
 */
/**
 * Whether app content must be hidden right now: lock state not yet known,
 * locked, or in the app switcher with the lock on. Native modals (Sheet) live in their own window
 * above the gate's overlay, so they read this and hide themselves.
 */
export const selectShouldHideContent = (
  s: Pick<AppLockState, 'ready' | 'checking' | 'locked' | 'enabled' | 'away'>,
) =>
  /* Mirrors AppLockGate's cover: unknown lock state (native only) hides too. */
  (biometricLockSupportedOnPlatform() && (!s.ready || s.checking)) ||
  s.locked ||
  (s.enabled && s.away);

export const useAppLock = create<AppLockState>((set, get) => ({
  ready: false,
  enabled: false,
  locked: false,
  checking: false,
  away: false,

  setAway: (away) => set({ away }),

  hydrate: async () => {
    if (!biometricLockSupportedOnPlatform()) {
      set({ ready: true, enabled: false, locked: false });
      return;
    }

    recheckOnActive = AppState.currentState === 'background';
    try {
      const enabled = await isBiometricLockEnabled();
      set({ ready: true, checking: false, enabled, locked: enabled || get().locked });
    } catch {
      /* Do not strand the app behind a blank cover. Show it unlocked for
         now and ask again the next time it comes to the foreground. */
      recheckOnActive = true;
      set({ ready: true, checking: false });
    }
  },

  setEnabled: async (enabled) => {
    await setBiometricLockEnabled(enabled);
    set({ enabled });
    if (!enabled) set({ locked: false });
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

  noteBecameActive: () => {
    const away = backgroundedAt;
    backgroundedAt = null;

    if (recheckOnActive) {
      recheckOnActive = false;
      /* The gate covers the app until we know. */
      set({ checking: true });
      void get().hydrate();
      return;
    }

    if (away === null) return;
    if (Date.now() - away < BIOMETRIC_LOCK_IDLE_MS) return;
    if (get().enabled) set({ locked: true });
  },
}));
