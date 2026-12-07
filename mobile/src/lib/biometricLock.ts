import AsyncStorage from '@react-native-async-storage/async-storage';
import * as LocalAuthentication from 'expo-local-authentication';
import { Platform } from 'react-native';

/**
 * Opt-in app lock (Face ID / fingerprint).
 *
 * Biometrics gate the UI on this device. They do not replace WAYOA sign-in,
 * and the preference ends with the session: Sign out turns it off, so the
 * next account on this phone chooses for itself.
 */

export const BIOMETRIC_LOCK_PREF_KEY = 'experience.biometric_lock';

/** How long the app may sit in the background before the lock returns. */
export const BIOMETRIC_LOCK_IDLE_MS = 60_000;

export function biometricLockSupportedOnPlatform(): boolean {
  return Platform.OS === 'ios' || Platform.OS === 'android';
}

export async function isBiometricLockEnabled(): Promise<boolean> {
  if (!biometricLockSupportedOnPlatform()) return false;
  return (await AsyncStorage.getItem(BIOMETRIC_LOCK_PREF_KEY)) === '1';
}

export async function setBiometricLockEnabled(enabled: boolean): Promise<void> {
  if (!biometricLockSupportedOnPlatform()) return;
  if (enabled) {
    await AsyncStorage.setItem(BIOMETRIC_LOCK_PREF_KEY, '1');
  } else {
    await AsyncStorage.removeItem(BIOMETRIC_LOCK_PREF_KEY);
  }
}

export type BiometricHardware = {
  available: boolean;
  enrolled: boolean;
  label: string;
};

export async function getBiometricHardware(): Promise<BiometricHardware> {
  if (!biometricLockSupportedOnPlatform()) {
    return { available: false, enrolled: false, label: 'Biometrics' };
  }

  const [hasHardware, enrolled, types] = await Promise.all([
    LocalAuthentication.hasHardwareAsync(),
    LocalAuthentication.isEnrolledAsync(),
    LocalAuthentication.supportedAuthenticationTypesAsync(),
  ]);

  return {
    available: hasHardware,
    enrolled,
    label: biometricLabel(types),
  };
}

function biometricLabel(types: LocalAuthentication.AuthenticationType[]): string {
  if (Platform.OS === 'ios') {
    if (types.includes(LocalAuthentication.AuthenticationType.FACIAL_RECOGNITION)) {
      return 'Face ID';
    }
    if (types.includes(LocalAuthentication.AuthenticationType.FINGERPRINT)) {
      return 'Touch ID';
    }
  }

  if (types.includes(LocalAuthentication.AuthenticationType.FINGERPRINT)) {
    return 'Fingerprint';
  }
  if (types.includes(LocalAuthentication.AuthenticationType.FACIAL_RECOGNITION)) {
    return 'Face unlock';
  }

  return Platform.OS === 'ios' ? 'Face ID' : 'Biometrics';
}

export type UnlockResult = 'success' | 'cancelled' | 'unavailable' | 'lockout' | 'failed';

/* The OS sheet makes iOS report the app as 'inactive'. The privacy cover
   reads this so it does not blank the screen behind Face ID. */
let promptsOpen = 0;

export function isBiometricPromptOpen(): boolean {
  return promptsOpen > 0;
}

/**
 * Prompts the OS for biometrics (with device passcode as the OS fallback).
 */
export async function promptBiometricUnlock(reason: string): Promise<UnlockResult> {
  if (!biometricLockSupportedOnPlatform()) return 'unavailable';

  const hardware = await getBiometricHardware();
  if (!hardware.available || !hardware.enrolled) return 'unavailable';

  promptsOpen += 1;
  try {
    const result = await LocalAuthentication.authenticateAsync({
      promptMessage: reason,
      cancelLabel: 'Cancel',
      disableDeviceFallback: false,
      /* iOS shows "Enter Password" for the device passcode when fallback is on. */
    });

    if (result.success) return 'success';
    switch (result.error) {
      case 'user_cancel':
      case 'system_cancel':
      case 'app_cancel':
        return 'cancelled';
      case 'lockout':
        return 'lockout';
      case 'not_enrolled':
      case 'not_available':
      case 'passcode_not_set':
        return 'unavailable';
      default:
        return 'failed';
    }
  } catch {
    return 'failed';
  } finally {
    promptsOpen -= 1;
  }
}
