import React from 'react';
import { WebView } from 'react-native-webview';

import { space } from '../theme';

/**
 * Leaflet in a WebView.
 *
 * Chosen over a native map SDK so the map works in Expo Go, needs no API key
 * and behaves identically on both platforms.
 */
export function MapCanvas({
  html,
  onSelect,
  background,
  minHeight = 96,
}: {
  html: string;
  onSelect: (id: string) => void;
  background: string;
  minHeight?: number;
}) {
  return (
    <WebView
      originWhitelist={['*']}
      source={{ html }}
      style={{ flex: 1, minHeight, marginTop: space.sm, backgroundColor: background }}
      onMessage={(event) => {
        const id = event.nativeEvent.data;
        if (id) onSelect(id);
      }}
    />
  );
}
