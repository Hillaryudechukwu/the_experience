import React, { useEffect } from 'react';
import { Modal, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { selectShouldHideContent, useAppLock } from '../store/appLock';
import { elevation, radius, space, useTheme } from '../theme';
import { Icon } from './Icon';
import { Row, T } from './primitives';

/**
 * Bottom sheet (Figma: 56 Overlays).
 *
 * Used for the score explanation, map selection and replan proposals — places
 * where the traveller needs more detail without losing the screen underneath.
 * The scrim is tappable because a sheet you cannot dismiss by looking away is a
 * trap.
 */
export function Sheet({
  visible,
  onClose,
  title,
  children,
  maxHeight = '85%',
}: {
  visible: boolean;
  onClose: () => void;
  title?: string;
  children: React.ReactNode;
  maxHeight?: number | `${number}%`;
}) {
  const colors = useTheme();
  /* A Modal is its own native window, above AppLockGate's overlay and
     privacy cover — so it steps aside while the app is locked or in the app
     switcher. The caller's `visible` is untouched: the sheet comes back once
     the traveller unlocks. */
  const hiddenByLock = useAppLock(selectShouldHideContent);

  useEffect(() => {
    if (Platform.OS !== 'web' || !visible || hiddenByLock) return;

    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') onClose();
    };

    window.addEventListener('keydown', onKey);

    return () => window.removeEventListener('keydown', onKey);
  }, [visible, hiddenByLock, onClose]);

  return (
    <Modal visible={visible && !hiddenByLock} transparent animationType="slide" onRequestClose={onClose} statusBarTranslucent>
      <View style={{ flex: 1, backgroundColor: colors.scrim, justifyContent: 'flex-end' }}>
        <Pressable
          accessibilityRole="button"
          style={{ flex: 1 }}
          onPress={onClose}
          accessibilityLabel="Close"
        />

        {/* The height limit sits on the child of the full-screen column. A
            percentage on anything deeper resolved against a parent sized by its
            own content, so a long list grew the sheet past the top of the
            screen, taking the title and close control with it. */}
        <SafeAreaView edges={['bottom']} style={{ backgroundColor: colors.background.elevated, maxHeight }}>
          <View
            style={{
              flexShrink: 1,
              backgroundColor: colors.background.elevated,
              borderTopLeftRadius: radius.sheet,
              borderTopRightRadius: radius.sheet,
              ...elevation.sheet,
            }}
          >
            <View style={{ alignItems: 'center', paddingTop: space.sm }}>
              <View style={{ width: 40, height: 4, borderRadius: 2, backgroundColor: colors.border.strong }} />
            </View>

            {/* The close control is unconditional. There is no swipe-to-dismiss on
                web, so a titleless sheet previously left tapping the scrim as the
                only way out — discoverable to nobody. */}
            <Row justify="space-between" style={{ paddingHorizontal: space.lg, paddingTop: space.md }}>
              {title ? <T variant="h3">{title}</T> : <View />}
              <Pressable
                onPress={onClose}
                hitSlop={14}
                accessibilityRole="button"
                accessibilityLabel="Close"
                style={{ width: 32, height: 32, alignItems: 'flex-end', justifyContent: 'center' }}
              >
                <Icon name="close" size={22} color={colors.text.secondary} />
              </Pressable>
            </Row>

            <ScrollView
              style={{ flexGrow: 0, flexShrink: 1 }}
              contentContainerStyle={{ padding: space.lg, paddingBottom: space.xxl }}
              showsVerticalScrollIndicator={false}
            >
              {children}
            </ScrollView>
          </View>
        </SafeAreaView>
      </View>
    </Modal>
  );
}
