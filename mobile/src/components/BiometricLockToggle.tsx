import React, { useEffect, useState } from 'react';
import { Platform, Pressable, Switch, View } from 'react-native';

import { BRAND } from '../brand';
import {
  biometricLockSupportedOnPlatform,
  getBiometricHardware,
  promptBiometricUnlock,
  type UnlockResult,
} from '../lib/biometricLock';
import { showAlert } from '../lib/alert';
import { useAppLock } from '../store/appLock';
import { space, useTheme } from '../theme';
import { Icon } from './Icon';
import { Divider, T } from './primitives';

/**
 * Opt-in Face ID / fingerprint lock on You.
 *
 * Hidden on web and when the device has no biometrics (unless the lock is
 * already on, so it can still be turned off). Enabling always proves the
 * hardware first so a dead toggle cannot strand someone on a lock screen.
 */
export function BiometricLockToggle() {
  const colors = useTheme();
  const enabled = useAppLock((s) => s.enabled);
  const setEnabled = useAppLock((s) => s.setEnabled);
  const [label, setLabel] = useState('Biometrics');
  const [supported, setSupported] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!biometricLockSupportedOnPlatform()) return;
    void getBiometricHardware().then((hw) => {
      setLabel(hw.label);
      setSupported(hw.available && hw.enrolled);
    });
  }, []);

  /* Stay visible while the lock is on even if biometrics went away (Face ID
     reset, fingerprints deleted) — otherwise only signing out turns it off. */
  if (Platform.OS === 'web' || (!supported && !enabled)) return null;

  const explainFailure = (result: UnlockResult) => {
    if (result === 'unavailable') {
      showAlert(`${label} unavailable`, `Set up ${label} in your device settings first.`);
    } else if (result === 'lockout') {
      showAlert(`${label} is locked`, `Too many attempts. Unlock your phone with its passcode, then try again.`);
    } else if (result === 'failed') {
      showAlert(`Couldn't confirm it's you`, `Try ${label} again.`);
    }
  };

  const toggle = async (next: boolean) => {
    if (busy) return;
    setBusy(true);
    try {
      if (next) {
        const result = await promptBiometricUnlock(`Turn on ${label} lock for ${BRAND.name}`);
        if (result !== 'success') {
          explainFailure(result);
          return;
        }
        await setEnabled(true);
        return;
      }

      const result = await promptBiometricUnlock(`Turn off ${label} lock`);
      /* No biometrics left to ask: they are already past the lock, so let
         them switch it off rather than strand the setting. */
      if (result !== 'success' && result !== 'unavailable') {
        explainFailure(result);
        return;
      }
      await setEnabled(false);
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <Pressable
        accessibilityRole="switch"
        accessibilityState={{ checked: enabled, disabled: busy }}
        accessibilityLabel={`Unlock with ${label}`}
        onPress={() => void toggle(!enabled)}
        style={({ pressed }) => ({ opacity: pressed || busy ? 0.7 : 1 })}
      >
        <View
          style={{
            padding: space.md,
            flexDirection: 'row',
            alignItems: 'center',
            justifyContent: 'space-between',
            gap: space.md,
          }}
        >
          <View style={{ flex: 1, gap: 4 }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: space.sm }}>
              <Icon name="lock" size={18} color={colors.text.secondary} />
              <T variant="body">Unlock with {label}</T>
            </View>
            <T variant="caption" color={colors.text.tertiary}>
              Require {label} when you open {BRAND.name} again on this phone.
            </T>
          </View>
          <Switch
            value={enabled}
            disabled={busy}
            onValueChange={(value) => void toggle(value)}
            trackColor={{ false: colors.border.strong, true: colors.action.primary }}
            thumbColor={colors.background.elevated}
          />
        </View>
      </Pressable>
      <Divider />
    </>
  );
}
