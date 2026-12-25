import { useEffect } from 'react';
import { AccessibilityInfo, Platform } from 'react-native';

/** Live regions cover Android and web; VoiceOver has to be told. */
export function useAnnounce(message: string | null | undefined): void {
  useEffect(() => {
    if (message && Platform.OS === 'ios') AccessibilityInfo.announceForAccessibility(message);
  }, [message]);
}
