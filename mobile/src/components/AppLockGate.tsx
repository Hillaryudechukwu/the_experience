import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, BackHandler, Platform, StyleSheet, View } from 'react-native';
import { useRouter } from 'expo-router';
import * as ScreenCapture from 'expo-screen-capture';

import { useLogout } from '../api/hooks';
import { BRAND } from '../brand';
import {
  getBiometricHardware,
  isBiometricPromptOpen,
  promptBiometricUnlock,
} from '../lib/biometricLock';
import { confirmAction, showAlert } from '../lib/alert';
import { useAppLock } from '../store/appLock';
import { space, useTheme } from '../theme';
import { WayoaLogo } from './WayoaLogo';
import { Button, Gutter, T } from './primitives';

/**
 * Device app lock overlay.
 *
 * Renders above the product when a signed-in traveller has opted in. The
 * Sanctum token stays on the device; biometrics only reveal the UI.
 */
export function AppLockGate({ children }: { children: React.ReactNode }) {
  const hydrate = useAppLock((s) => s.hydrate);
  const ready = useAppLock((s) => s.ready);
  const checking = useAppLock((s) => s.checking);
  const locked = useAppLock((s) => s.locked);
  const enabled = useAppLock((s) => s.enabled);
  const away = useAppLock((s) => s.away);
  const setAway = useAppLock((s) => s.setAway);
  const noteBackgrounded = useAppLock((s) => s.noteBackgrounded);
  const noteBecameActive = useAppLock((s) => s.noteBecameActive);

  useEffect(() => {
    void hydrate();
  }, [hydrate]);

  /* Android never reports 'inactive', and 'background' lands after the
     Recents snapshot, so the privacy cover is too late there. FLAG_SECURE
     blanks the snapshot instead — it also blocks screenshots, which is the
     price of the lock the traveller chose. */
  useEffect(() => {
    if (Platform.OS !== 'android') return;
    const toggle = enabled
      ? ScreenCapture.preventScreenCaptureAsync(SCREEN_CAPTURE_KEY)
      : ScreenCapture.allowScreenCaptureAsync(SCREEN_CAPTURE_KEY);
    void toggle.catch(() => undefined);
  }, [enabled]);

  useEffect(() => {
    if (Platform.OS === 'web') return;

    const sub = AppState.addEventListener('change', (next) => {
      /* Cover before the OS takes the app-switcher snapshot — but not for
         our own Face ID sheet, which also makes iOS report 'inactive'. */
      if (next === 'inactive' && !isBiometricPromptOpen()) setAway(true);
      if (next === 'background') {
        setAway(true);
        noteBackgrounded();
      }
      if (next === 'active') {
        /* Lock (or re-cover) first; both updates land in one render, so the
           app is never shown between the cover and the lock screen. */
        noteBecameActive();
        setAway(false);
      }
    });

    return () => sub.remove();
  }, [noteBackgrounded, noteBecameActive, setAway]);

  /* Until the preference is read we cannot know whether to lock, so on a
     device that could lock, nothing behind the gate is shown or tappable. */
  const pending = (!ready || checking) && Platform.OS !== 'web';
  const hidden = locked || pending;
  const covered = pending || (enabled && away && !locked);

  return (
    <View style={styles.fill}>
      <View
        style={styles.fill}
        pointerEvents={hidden ? 'none' : 'auto'}
        /* pointerEvents does not stop a screen reader; hide the subtree too
           (Android: importantForAccessibility, iOS: accessibilityElementsHidden). */
        importantForAccessibility={hidden ? 'no-hide-descendants' : 'auto'}
        accessibilityElementsHidden={hidden}
      >
        {children}
      </View>
      {ready && locked ? <LockOverlay /> : null}
      {covered ? <PrivacyCover /> : null}
    </View>
  );
}

const SCREEN_CAPTURE_KEY = 'app-lock';

/** Plain cover while the lock state is unknown, and in the app switcher. */
function PrivacyCover() {
  const colors = useTheme();
  return <View style={[styles.overlay, { backgroundColor: colors.background.base }]} />;
}

function LockOverlay() {
  const colors = useTheme();
  const router = useRouter();
  const unlock = useAppLock((s) => s.unlock);
  const logout = useLogout();
  const [label, setLabel] = useState('Biometrics');
  const [busy, setBusy] = useState(false);
  const prompted = useRef(false);

  useEffect(() => {
    void getBiometricHardware().then((hw) => setLabel(hw.label));
  }, []);

  /* Android back would otherwise pop the hidden stack behind the lock.
     Swallow it; Home still leaves the app. */
  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => true);
    return () => sub.remove();
  }, []);

  const tryUnlock = useCallback(async () => {
    if (busy) return;
    setBusy(true);
    try {
      const result = await promptBiometricUnlock(`Unlock ${BRAND.name}`);
      if (result === 'success') {
        unlock();
        return;
      }
      if (result === 'unavailable') {
        showAlert(
          `${label} unavailable`,
          `Turn on ${label} in your device settings, or sign in with your password.`,
        );
      } else if (result === 'lockout') {
        showAlert(
          `${label} is locked`,
          `Too many attempts. Unlock your phone with its passcode to reset ${label}, or sign in with your password.`,
        );
      } else if (result === 'failed') {
        showAlert(`Couldn't confirm it's you`, `Try ${label} again, or sign in with your password.`);
      }
    } finally {
      setBusy(false);
    }
  }, [busy, label, unlock]);

  useEffect(() => {
    if (prompted.current) return;
    prompted.current = true;
    void tryUnlock();
  }, [tryUnlock]);

  const usePasswordInstead = () => {
    confirmAction(
      'Sign in with password?',
      'This signs you out on this phone so you can enter your WAYOA password.',
      {
        confirmLabel: 'Sign out',
        cancelLabel: 'Stay locked',
        destructive: true,
        onConfirm: async () => {
          try {
            await logout.mutateAsync();
            unlock();
            router.replace('/account/login');
          } catch {
            /* hook alerts */
          }
        },
      },
    );
  };

  return (
    <View
      accessibilityViewIsModal
      style={[styles.overlay, { backgroundColor: colors.background.base }]}
    >
      <Gutter style={styles.content}>
        <WayoaLogo variant="full" size="md" />
        <T variant="displayL">{BRAND.name} is locked</T>
        <T variant="body" color={colors.text.secondary}>
          Use {label} to open your trips on this phone. Your account stays signed in.
        </T>
        <Button
          label={busy ? 'Waiting…' : `Unlock with ${label}`}
          size="large"
          onPress={() => void tryUnlock()}
          disabled={busy || logout.isPending}
        />
        <Button
          label="Sign in with password instead"
          tone="secondary"
          onPress={usePasswordInstead}
          disabled={busy || logout.isPending}
        />
      </Gutter>
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  overlay: {
    ...StyleSheet.absoluteFill,
    zIndex: 1000,
    elevation: 1000,
  },
  content: {
    flex: 1,
    justifyContent: 'center',
    gap: space.md,
    paddingBottom: space.xxl,
  },
});
