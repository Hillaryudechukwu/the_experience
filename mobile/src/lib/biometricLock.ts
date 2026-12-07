import AsyncStorage from '@react-native-async-storage/async-storage';
import * as LocalAuthentication from 'expo-local-authentication';
import { Platform } from 'react-native';

/**
 * Opt-in app lock (Face ID / fingerprint).
 *
 * Biometrics gate the UI on this device. They do not replace WAYOA sign-in,
 * and they do not keep a session after Sign out — the Sanctum token still does.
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

export type UnlockResult = 'success' | 'cancelled' | 'unavailable' | 'failed';

/**
 * Prompts the OS for biometrics (with device passcode as the OS fallback).
 */
export async function promptBiometricUnlock(reason: string): Promise<UnlockResult> {
  if (!biometricLockSupportedOnPlatform()) return 'unavailable';

  const hardware = await getBiometricHardware();
  if (!hardware.available || !hardware.enrolled) return 'unavailable';

  try {
    const result = await LocalAuthentication.authenticateAsync({
      promptMessage: reason,
      cancelLabel: 'Cancel',
      disableDeviceFallback: false,
      /* iOS shows "Enter Password" for the device passcode when fallback is on. */
    });

    if (result.success) return 'success';
    if (result.error === 'user_cancel' || result.error === 'system_cancel' || result.error === 'app_cancel') {
      return 'cancelled';
    }
    return 'failed';
  } catch {
    return 'failed';
  }
}
