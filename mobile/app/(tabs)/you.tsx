import React from 'react';
import { Linking, Pressable, Share, View } from 'react-native';
import { useRouter } from 'expo-router';

import { API_URL, http } from '../../src/api/client';
import { BRAND } from '../../src/brand';
import {
  useEntitlement,
  useExperienceDna,
  useExportPrivacyData,
  useLogout,
  usePassport,
  useProfile,
  useUpdateProfile,
} from '../../src/api/hooks';
import { Avatar } from '../../src/components/Avatar';
import { BiometricLockToggle } from '../../src/components/BiometricLockToggle';
import { Icon, type IconName } from '../../src/components/Icon';
import { Button, Card, CardPress, Chip, Divider, Gutter, LoadFailure, Loading, Note, Row, Screen, SectionHeader, T } from '../../src/components/primitives';
import { confirmAction, showAlert } from '../../src/lib/alert';
import { titleCase } from '../../src/lib/format';
import { INTERESTS as INTEREST_OPTIONS } from '../../src/lib/reasons';
import { PRIVACY_POLICY_URL, TERMS_URL } from '../../src/lib/legal';
import { useSession } from '../../src/store/session';
import { radius, space, useTheme } from '../../src/theme';

/*
 * The policy lives on the web rather than in the bundle, so the app, the two
 * store listings and a reviewer with only a browser all read one document.
 *
 * It prefers a URL on a domain we own, because that is the one the listings
 * carry and it has to survive the backend moving host — a store listing
 * pointing at a dead policy is a compliance failure, not a broken link. The
 * copy served beside the API is the fallback for development and for any build
 * that has not been given the public address.
 */
const INTERESTS = [
  'history', 'food', 'culture', 'architecture', 'nature', 'art', 'music',
  'shopping', 'nightlife', 'sport', 'photography', 'wellness', 'family',
  'adventure', 'local_life',
];

/* Same names as onboarding, so "Local culture" does not become "Culture" here. */
const INTEREST_LABELS: Record<string, string> = Object.fromEntries(INTEREST_OPTIONS.map((i) => [i.key, i.label]));

/**
 * You (Figma: 40).
 *
 * Personalisation is shown, not hidden. The DNA bars are the system explaining
 * what it thinks it knows, and every one of them is editable — a profile you
 * cannot correct is a profile you cannot trust.
 */
export default function You() {
  const colors = useTheme();
  const router = useRouter();
  const session = useSession();

  const { data: profile, isLoading, isError, refetch } = useProfile();
  const { data: entitlement, isLoading: entitlementLoading } = useEntitlement();
  const { data: dna } = useExperienceDna();
  const { data: passport } = usePassport();
  const update = useUpdateProfile();
  const logout = useLogout();
  const exportPrivacy = useExportPrivacyData();

  /* Loading and "did not load" are different states. Collapsing them into one
     spinner meant a failed request turned forever. */
  if (isLoading) {
    return (
      <Screen>
        <Loading />
      </Screen>
    );
  }

  if (isError || !profile) {
    return (
      <Screen>
        <Gutter>
          <LoadFailure title="Your profile did not load" onRetry={() => refetch()} />
        </Gutter>
      </Screen>
    );
  }

  const selected = new Set(profile.interests.filter((i) => i.weight >= 50).map((i) => i.interest));

  const forgetLocation = async () => {
    try {
      const result = await http.delete<{ deleted_snapshots: number }>('/privacy/location-history');
      showAlert('Deleted', `Removed ${result.deleted_snapshots} stored context snapshots.`);
    } catch (cause) {
      showAlert('Could not delete', cause instanceof Error ? cause.message : 'Try again.');
    }
  };

  const downloadMyData = async () => {
    try {
      const payload = await exportPrivacy.mutateAsync();
      await Share.share({
        title: `My ${BRAND.name} data`,
        message: JSON.stringify(payload, null, 2),
      });
    } catch {
      /* hook or share alerts */
    }
  };

  return (
    <Screen>
      <Gutter style={{ paddingTop: space.sm }}>
        <T variant="displayL">You</T>
        {profile.is_guest ? (
          <View style={{ marginTop: space.md, gap: space.sm }}>
            <Note tone="info" icon={<Icon name="info" size={16} color={colors.action.onSoft} />}>
              {entitlementLoading
                ? 'Browsing as a guest.'
                : entitlement?.can_use
                ? 'Browsing as a guest. Create an account when you want this trip on another device.'
                : 'Browsing as a guest. A month unlocks saving, planning and booking. Create an account when you want them on another device.'}
            </Note>
            <Row gap={space.sm} wrap>
              <Button label="Create an account" onPress={() => router.push('/account/register')} />
              <Button label="Sign in" tone="secondary" onPress={() => router.push('/account/login')} />
            </Row>
          </View>
        ) : (
          <Card style={{ marginTop: space.md }}>
            <Row gap={space.md} align="center" style={{ padding: space.md }}>
              <Avatar initials={profile.account?.initials} size={64} />
              <View style={{ flex: 1, gap: 2 }}>
                <T variant="h3" numberOfLines={1}>
                  {profile.account?.name ?? profile.display_name ?? 'Your account'}
                </T>
                {profile.account?.email ? (
                  <T variant="small" color={colors.text.secondary} numberOfLines={1}>
                    {profile.account.email}
                  </T>
                ) : null}
                <T variant="caption" color={colors.text.tertiary}>
                  {accountLine(profile.account?.member_since, profile.providers ?? [], profile.has_password === true)}
                </T>
              </View>
            </Row>
            <Divider />
            <T variant="small" color={colors.text.secondary} style={{ padding: space.md }}>
              Your trips, plans and bookings follow this account across devices.
            </T>
          </Card>
        )}
      </Gutter>

      {/* ── Experience DNA ─────────────────────────────────────────────── */}
      {dna ? (
        <Gutter>
          <SectionHeader title="Your Experience DNA" caption="What we have learned, and what you told us" />
          <Card tone="warm">
            <View style={{ padding: space.md, gap: space.md }}>
              <Row justify="space-between" align="flex-start">
                <View style={{ flex: 1 }}>
                  <T variant="h2">{dna.travel_style}</T>
                  <T variant="small" color={colors.text.secondary}>
                    {dna.preferred_pace}
                  </T>
                </View>
                {dna.typical_spend ? (
                  <View style={{ alignItems: 'flex-end' }}>
                    <T variant="label" color={colors.text.tertiary}>
                      Typical
                    </T>
                    <T variant="bodyStrong">{dna.typical_spend.formatted}/day</T>
                  </View>
                ) : null}
              </Row>

              <View style={{ gap: space.xs }}>
                {dna.interests.slice(0, 6).map((interest) => (
                  <View key={interest.interest} style={{ gap: 5 }}>
                    <Row justify="space-between">
                      <Row gap={6}>
                        <T variant="small">{interest.label}</T>
                        {interest.learned ? (
                          <T variant="caption" color={colors.text.tertiary}>
                            learned
                          </T>
                        ) : null}
                      </Row>
                      <T variant="smallStrong" color={colors.text.secondary}>
                        {interest.percent}%
                      </T>
                    </Row>
                    <View style={{ height: 6, borderRadius: 3, backgroundColor: colors.background.elevated }}>
                      <View
                        style={{
                          width: `${interest.percent}%`,
                          height: 6,
                          borderRadius: 3,
                          backgroundColor: colors.action.primary,
                        }}
                      />
                    </View>
                  </View>
                ))}
              </View>

              {!dna.is_complete ? (
                <T variant="caption" color={colors.text.tertiary}>
                  Pick a few more interests below and this gets noticeably sharper.
                </T>
              ) : null}
            </View>
          </Card>
        </Gutter>
      ) : null}

      {/* ── Passport ───────────────────────────────────────────────────── */}
      {passport ? (
        <Gutter>
          <SectionHeader title="Passport" action="Open" onAction={() => router.push('/passport')} />
          <Card>
            <CardPress onPress={() => router.push('/passport')} accessibilityLabel="Open your passport">
              <Row justify="space-around" style={{ padding: space.lg }}>
                <Stat label="Experiences" value={passport.totals.experiences} />
                <Stat label="Cities" value={passport.totals.cities} />
                <Stat label="Countries" value={passport.totals.countries} />
              </Row>
            </CardPress>
          </Card>
        </Gutter>
      ) : null}

      {/* ── Interests ──────────────────────────────────────────────────── */}
      <Gutter>
        <SectionHeader title="Interests" />
        <Row gap={space.xs} wrap>
          {INTERESTS.map((key) => (
            <Chip
              key={key}
              label={INTEREST_LABELS[key] ?? titleCase(key)}
              selected={selected.has(key)}
              tone="accent"
              onPress={() => update.mutate({ interests: { [key]: selected.has(key) ? 10 : 85 } })}
            />
          ))}
        </Row>
      </Gutter>

      {/* ── Travel style ───────────────────────────────────────────────── */}
      <Gutter>
        <SectionHeader title="Pace" />
        <Row gap={space.xs}>
          {(['slow', 'moderate', 'fast'] as const).map((pace) => (
            <Chip
              key={pace}
              label={pace === 'slow' ? 'Slow' : pace === 'fast' ? 'Packed' : 'Balanced'}
              selected={profile.travel_pace === pace}
              onPress={() => update.mutate({ travel_pace: pace })}
            />
          ))}
        </Row>

        <SectionHeader title="Walking" />
        <Row gap={space.xs}>
          {(['low', 'medium', 'high'] as const).map((tolerance) => (
            <Chip
              key={tolerance}
              label={tolerance === 'low' ? 'Keep it short' : tolerance === 'high' ? 'Happy to walk' : 'Some walking'}
              selected={profile.walking_tolerance === tolerance}
              onPress={() => update.mutate({ walking_tolerance: tolerance })}
            />
          ))}
        </Row>
      </Gutter>

      {/* ── Privacy ────────────────────────────────────────────────────── */}
      <Gutter>
        <SectionHeader title="Location and privacy" />
        <Row gap={space.xs} wrap>
          {(['precise', 'approximate', 'off'] as const).map((mode) => (
            <Chip
              key={mode}
              label={mode === 'precise' ? 'Precise' : mode === 'approximate' ? 'Approximate' : 'City only'}
              selected={
                mode === 'off'
                  ? session.locationSource === 'destination'
                  : session.locationSource === 'device' && session.locationPrecision === mode
              }
              onPress={() => session.setLocationPrecision(mode)}
            />
          ))}
        </Row>
        <View style={{ marginTop: space.sm }}>
          <Note>
            Approximate rounds your position to about a kilometre before anything sees it. City only uses the city
            centre instead — everything still works.
          </Note>
        </View>
      </Gutter>

      {/* ── Links ──────────────────────────────────────────────────────── */}
      <Gutter style={{ marginTop: space.xl }}>
        <Card>
          <LinkRow
            icon="info"
            label="Notifications"
            onPress={() => router.push('/account/notifications')}
          />
          <Divider />
          <LinkRow
            icon="lock"
            label={exportPrivacy.isPending ? 'Preparing export…' : 'Download my data'}
            onPress={downloadMyData}
          />
          <Divider />
          <LinkRow icon="lock" label="Delete my stored location history" onPress={forgetLocation} />
          <Divider />
          <LinkRow icon="compass" label="Start a new journey" onPress={() => router.push('/onboarding')} />
          <Divider />
          <LinkRow icon="info" label="City essentials" onPress={() => router.push('/essentials')} />
        </Card>
      </Gutter>

      {/* ── Account ────────────────────────────────────────────────────
          Both stores require these two to be reachable from inside the app:
          a policy a traveller can actually read, and a way out. Neither is
          buried behind a support email. */}
      <Gutter style={{ marginTop: space.lg }}>
        <Card>
          {!profile.is_guest ? (
            <>
              <BiometricLockToggle />
              <LinkRow
                icon="close"
                label="Sign out"
                onPress={() =>
                  confirmAction('Sign out?', 'This device goes back to browsing as a guest.', {
                    confirmLabel: 'Sign out',
                    cancelLabel: 'Stay signed in',
                    destructive: true,
                    onConfirm: async () => {
                      try {
                        await logout.mutateAsync();
                        router.replace('/(tabs)/you');
                      } catch {
                        /* hook alerts */
                      }
                    },
                  })
                }
              />
              <Divider />
            </>
          ) : null}
          <LinkRow
            icon="lock"
            label="Privacy policy"
            onPress={async () => {
              /*
               * Not swallowed. This was `.catch(() => {})`, so a device that
               * cannot open the URL — no browser, offline, a malformed host
               * from a misconfigured build — answered the tap by doing
               * absolutely nothing.
               *
               * Both stores require this control and a reviewer will press it.
               * A dead button is a rejection; an address they can read is not.
               */
              try {
                await Linking.openURL(PRIVACY_POLICY_URL);
              } catch {
                showAlert('Could not open the policy', PRIVACY_POLICY_URL);
              }
            }}
          />
          <Divider />
          <LinkRow
            icon="sparkle"
            label="Subscription"
            onPress={() => router.push('/subscription')}
          />
          <Divider />
          <LinkRow
            icon="info"
            label="Terms of use"
            onPress={async () => {
              /* Required in the listing and in the app once there is a
                 subscription, and a reviewer presses both. */
              try {
                await Linking.openURL(TERMS_URL);
              } catch {
                showAlert('Could not open the terms', TERMS_URL);
              }
            }}
          />
          <Divider />
          <LinkRow
            icon="close"
            label="Delete my account"
            tone="destructive"
            onPress={() => router.push('/account/delete')}
          />
        </Card>
      </Gutter>

      <Gutter style={{ marginTop: space.lg }}>
        <Pressable
          onPress={() =>
            confirmAction('Reset this device', 'Clears your local session. Saved data stays on the server.', {
              confirmLabel: 'Reset',
              destructive: true,
              onConfirm: async () => {
                await session.reset();
                router.replace('/onboarding');
              },
            })
          }
          style={{ alignItems: 'center', paddingVertical: space.sm }}
        >
          <T variant="small" color={colors.text.tertiary}>
            Reset this device
          </T>
        </Pressable>
      </Gutter>
    </Screen>
  );
}

function Stat({ label, value }: { label: string; value: number }) {
  const colors = useTheme();

  return (
    <View style={{ alignItems: 'center', gap: 2 }}>
      <T variant="h1">{value}</T>
      <T variant="caption" color={colors.text.secondary}>
        {label}
      </T>
    </View>
  );
}

function LinkRow({
  icon,
  label,
  onPress,
  tone = 'neutral',
}: {
  icon: IconName;
  label: string;
  onPress: () => void;
  tone?: 'neutral' | 'destructive';
}) {
  const colors = useTheme();
  const ink = tone === 'destructive' ? colors.status.error : colors.text.secondary;

  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      style={({ pressed }) => ({ opacity: pressed ? 0.7 : 1 })}
    >
      <Row justify="space-between" style={{ padding: space.md }}>
        <Row gap={space.sm}>
          <Icon name={icon} size={18} color={ink} />
          <T variant="body" color={tone === 'destructive' ? colors.status.error : undefined}>
            {label}
          </T>
        </Row>
        <Icon name="chevron" size={16} color={colors.text.tertiary} />
      </Row>
    </Pressable>
  );
}

/** "Member since Oct 2026 · Signed in with Google". */
function accountLine(memberSince: string | undefined, providers: string[], hasPassword: boolean): string {
  const names: Record<string, string> = { google: 'Google', apple: 'Apple' };
  const methods = [...providers.map((p) => names[p] ?? p), ...(hasPassword ? ['email'] : [])];
  const since = memberSince
    ? new Date(`${memberSince}T00:00:00Z`).toLocaleDateString('en-GB', { month: 'short', year: 'numeric', timeZone: 'UTC' })
    : null;

  return [since ? `Member since ${since}` : null, methods.length > 0 ? `Signed in with ${methods.join(' or ')}` : null]
    .filter(Boolean)
    .join(' · ');
}
