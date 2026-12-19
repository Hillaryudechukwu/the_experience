import React, { useEffect, useMemo, useState } from 'react';
import { AccessibilityInfo, Pressable, ScrollView, View, useWindowDimensions } from 'react-native';
import { useRouter } from 'expo-router';

import { useDiscovery } from '../../src/api/hooks';
import type { ExperienceCard } from '../../src/api/types';
import { ScoreRing } from '../../src/components/ExperienceScore';
import { Icon } from '../../src/components/Icon';
import { MapCanvas } from '../../src/components/MapCanvas';
import { Photo } from '../../src/components/Photo';
import { Sheet } from '../../src/components/Sheet';
import { Button, Chip, EmptyState, Gutter, Loading, Note, Row, Screen, T } from '../../src/components/primitives';
import { toFitReasons, WhyThisFits } from '../../src/components/WhyThisFits';
import { useSession } from '../../src/store/session';
import { radius, scoreBand, space, useTheme } from '../../src/theme';

const FILTERS = [
  { key: 'must_experience', label: 'Must see' },
  { key: 'hidden_gem', label: 'Hidden gems' },
  { key: 'free', label: 'Free' },
  { key: 'food_experience', label: 'Food' },
  { key: 'culture', label: 'Culture' },
  { key: 'family', label: 'Kids' },
];

/**
 * Map (Figma: 21).
 *
 * Pins are named by venue, not by score. A list of every match, including
 * places with no coordinates, is the way to reach overlapping or unmapped
 * results without relying on the embedded map.
 */
export default function MapScreen() {
  const colors = useTheme();
  const router = useRouter();
  const session = useSession();
  const { height: windowHeight, width: windowWidth } = useWindowDimensions();
  const landscape = windowWidth > windowHeight;
  const shortViewport = windowHeight < 500 || landscape;
  const veryShort = windowHeight < 420;
  /* Ask sits above the tab bar. Short landscape screens cannot keep a 96px
     map and a two-row list without painting the last row under the tabs. */
  const askClearance = veryShort ? 72 : shortViewport ? 112 : windowHeight < 600 ? 108 : 180;
  const listHeight = veryShort ? 56 : shortViewport ? 72 : 120;
  const mapMinHeight = veryShort ? 48 : 96;
  const [filters, setFilters] = useState<string[]>([]);
  const [selected, setSelected] = useState<ExperienceCard | null>(null);
  const [cluster, setCluster] = useState<ExperienceCard[] | null>(null);

  const discovery = useDiscovery('now', { categories: filters, limit: 40 });
  const cards = discovery.data?.data ?? [];

  const settled = !discovery.isLoading && !discovery.isError && !!discovery.data;
  const count = cards.length;
  const mappedCount = cards.filter((card) => card.location).length;
  const unmappedCount = count - mappedCount;
  const countLabel = `${count} ${count === 1 ? 'place' : 'places'}${filters.length > 0 ? ' match your filters' : ''}`;
  const mappedLabel =
    unmappedCount > 0
      ? `${mappedCount} on the map · ${unmappedCount} without a location`
      : countLabel;

  useEffect(() => {
    if (settled) AccessibilityInfo.announceForAccessibility(`${countLabel}. ${mappedLabel}`);
  }, [settled, countLabel, mappedLabel]);

  const centre = useMemo(() => {
    if (session.coords) return session.coords;
    const first = cards.find((card) => card.location);

    return first?.location ? { lat: first.location.lat, lng: first.location.lng } : { lat: 51.5074, lng: -0.1278 };
  }, [cards, session.coords]);

  const markers = useMemo(
    () =>
      cards
        .filter((card) => card.location)
        .map((card) => ({
          id: card.id,
          lat: card.location!.lat,
          lng: card.location!.lng,
          title: card.title,
          score: card.experience_score ?? 0,
          colour: scoreBand(card.experience_score ?? 0, colors).ring,
        })),
    [cards, colors],
  );

  const html = useMemo(
    () => buildHtml(centre, markers, colors.background.base, colors.text.primary),
    [centre, markers, colors.background.base, colors.text.primary],
  );

  const openCard = (card: ExperienceCard) => {
    setCluster(null);
    setSelected(card);
  };

  const onMapSelect = (token: string) => {
    if (token.startsWith('cluster:')) {
      const ids = token.slice('cluster:'.length).split(',').filter(Boolean);
      setCluster(cards.filter((card) => ids.includes(card.id)));
      return;
    }

    setSelected(cards.find((card) => card.id === token) ?? null);
  };

  return (
    <Screen scroll={false}>
      <Gutter style={{ paddingTop: space.sm, paddingBottom: space.xs }}>
        <T variant="h2">Map</T>
      </Gutter>

      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        contentContainerStyle={{ paddingHorizontal: space.lg, gap: space.xs, paddingBottom: space.xs }}
        style={{ flexGrow: 0 }}
      >
        {FILTERS.map((filter) => (
          <Chip
            key={filter.key}
            label={filter.label}
            selected={filters.includes(filter.key)}
            tone="accent"
            size="small"
            onPress={() =>
              setFilters((current) =>
                current.includes(filter.key) ? current.filter((f) => f !== filter.key) : [...current, filter.key],
              )
            }
          />
        ))}
      </ScrollView>

      {settled ? (
        <Gutter style={{ paddingBottom: space.xs }}>
          <Row justify="space-between" gap={space.sm}>
            <T variant="small" color={colors.text.secondary} style={{ flex: 1 }}>
              {mappedLabel}
            </T>
            {filters.length > 0 ? (
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Clear filters"
                hitSlop={10}
                onPress={() => setFilters([])}
                style={{ minHeight: 44, justifyContent: 'center' }}
              >
                <T variant="smallStrong" color={colors.action.primary}>
                  Clear filters
                </T>
              </Pressable>
            ) : null}
          </Row>
        </Gutter>
      ) : null}

      {discovery.isLoading ? (
        <Loading label="Placing pins" />
      ) : settled && count === 0 && filters.length > 0 ? (
        <Gutter>
          <EmptyState
            title="No places match these filters"
            body="Try taking one off, or clear them to see everything nearby."
            action={<Button label="Clear filters" tone="secondary" onPress={() => setFilters([])} />}
          />
        </Gutter>
      ) : count === 0 ? (
        <Gutter>
          <Note>Nothing to plot yet. Pick a city on the Discover tab first.</Note>
        </Gutter>
      ) : (
        <View style={{ flex: 1, paddingBottom: askClearance }}>
          {markers.length > 0 ? (
            <MapCanvas html={html} background={colors.background.base} onSelect={onMapSelect} minHeight={mapMinHeight} />
          ) : (
            <Gutter>
              <Note>These results have no map location. Choose one from the list.</Note>
            </Gutter>
          )}
          <MapPlaceList cards={cards} onOpen={openCard} listHeight={listHeight} reserveAsk={windowWidth >= 360} />
        </View>
      )}

      <Sheet visible={!!cluster} onClose={() => setCluster(null)} title="Places here">
        {cluster ? (
          <View style={{ gap: space.sm }}>
            {cluster.map((card) => (
              <Button
                key={card.id}
                label={placeLabel(card)}
                tone="secondary"
                onPress={() => openCard(card)}
              />
            ))}
          </View>
        ) : null}
      </Sheet>

      <Sheet visible={!!selected} onClose={() => setSelected(null)}>
        {selected ? (
          <View style={{ gap: space.md }}>
            <View style={{ borderRadius: radius.card, overflow: 'hidden' }}>
              <Photo
                id={selected.id}
                uri={selected.image_url}
                attribution={selected.image_attribution}
                category={selected.categories[0]?.key}
                height={150}
              />
            </View>

            <Row justify="space-between" align="flex-start" gap={space.sm}>
              <View style={{ flex: 1, gap: 4 }}>
                <T variant="h2" numberOfLines={2}>
                  {selected.title}
                </T>
                {selected.location?.neighbourhood ? (
                  <Row gap={5}>
                    <Icon name="location" size={14} color={colors.text.tertiary} />
                    <T variant="small" color={colors.text.secondary}>
                      {selected.location.neighbourhood}
                    </T>
                  </Row>
                ) : null}
              </View>
              {selected.experience_score !== null ? <ScoreRing score={selected.experience_score} size="medium" /> : null}
            </Row>

            <Row gap={space.md} wrap>
              {selected.travel ? (
                <Row gap={5}>
                  <Icon name={selected.travel.mode === 'walk' ? 'walk' : 'transit'} size={15} color={colors.text.tertiary} />
                  <T variant="small" color={colors.text.secondary}>
                    {selected.travel.minutes} min away
                  </T>
                </Row>
              ) : null}
              <Row gap={5}>
                <Icon name="clock" size={15} color={colors.text.tertiary} />
                <T variant="small" color={colors.text.secondary}>
                  {selected.duration_minutes} min
                </T>
              </Row>
              <Row gap={5}>
                <Icon name="money" size={15} color={colors.text.tertiary} />
                <T variant="small" color={selected.is_free ? colors.status.open : colors.text.secondary}>
                  {selected.is_free ? 'Free' : (selected.price_from?.formatted ?? 'Price not verified')}
                </T>
              </Row>
            </Row>

            {selected.why.length > 0 ? <WhyThisFits reasons={toFitReasons(selected.why.slice(0, 3))} /> : null}

            <Button
              label="Open experience"
              onPress={() => {
                const id = selected.id;
                setSelected(null);
                router.push(`/experience/${id}`);
              }}
            />
          </View>
        ) : null}
      </Sheet>
    </Screen>
  );
}

const ROW_ESTIMATE = 56;

/**
 * Only rows that intersect the list viewport are mounted as buttons.
 * Overflowing rows keep a layout box even when clipped, and Ask sits just
 * below this list, so an unclipped off-screen row would sit under Ask.
 */
function MapPlaceList({
  cards,
  onOpen,
  listHeight,
  reserveAsk,
}: {
  cards: ExperienceCard[];
  onOpen: (card: ExperienceCard) => void;
  listHeight: number;
  reserveAsk: boolean;
}) {
  const colors = useTheme();
  const [offset, setOffset] = useState(0);
  const [heights, setHeights] = useState<Record<string, number>>({});

  const heightAt = (card: ExperienceCard) => heights[card.id] ?? ROW_ESTIMATE;
  const tops: number[] = [];
  let total = 0;
  for (const card of cards) {
    tops.push(total);
    total += heightAt(card);
  }

  let start = 0;
  while (start < cards.length && tops[start] + heightAt(cards[start]) <= offset) start += 1;
  let end = start;
  /* Mount a row only when it fits. A one-pixel remainder still created a
     clipped button under the tab bar on short landscape screens. */
  while (end < cards.length && tops[end] + heightAt(cards[end]) <= offset + listHeight + 1) end += 1;
  if (end === start && start < cards.length) end = start + 1;

  const topSpacer = start < cards.length ? tops[start] : total;
  const bottomSpacer = Math.max(0, total - (end < cards.length ? tops[end] : total));

  return (
    <View style={{ maxHeight: listHeight, overflow: 'hidden' }}>
      <ScrollView
        accessibilityLabel="Places matching this map"
        accessibilityRole="list"
        tabIndex={0}
        style={{ maxHeight: listHeight }}
        contentContainerStyle={{ paddingHorizontal: space.lg, paddingBottom: reserveAsk ? space.sm : 72 }}
        scrollEventThrottle={16}
        onScroll={(event) => setOffset(event.nativeEvent.contentOffset.y)}
      >
        {topSpacer > 0 ? <View style={{ height: topSpacer }} /> : null}
        {cards.slice(start, end).map((card) => (
          <Pressable
            key={card.id}
            accessibilityRole="button"
            accessibilityLabel={placeLabel(card)}
            onPress={() => onOpen(card)}
            onLayout={(event) => {
              const height = Math.round(event.nativeEvent.layout.height);
              setHeights((current) => (current[card.id] === height ? current : { ...current, [card.id]: height }));
            }}
            style={{
              minHeight: 44,
              justifyContent: 'center',
              paddingVertical: space.xs,
              marginRight: reserveAsk ? 108 : 0,
              borderBottomWidth: 1,
              borderBottomColor: colors.border.subtle,
            }}
          >
            <T variant="bodyStrong" numberOfLines={2}>
              {card.title}
            </T>
            <T variant="caption" color={colors.text.tertiary}>
              {card.location ? `Score ${card.experience_score ?? 'not scored'}` : 'No map location'}
            </T>
          </Pressable>
        ))}
        {bottomSpacer > 0 ? <View style={{ height: bottomSpacer }} /> : null}
      </ScrollView>
    </View>
  );
}

function placeLabel(card: ExperienceCard): string {
  const score = card.experience_score !== null ? `, score ${card.experience_score}` : '';

  return `${card.title}${score}, open details`;
}

type Marker = { id: string; lat: number; lng: number; title: string; score: number; colour: string };

function buildHtml(centre: { lat: number; lng: number }, markers: Marker[], background: string, ink: string): string {
  return `<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no"/>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"/>
<style>
  html, body, #map { margin:0; padding:0; height:100%; background:${background}; }
  .pin { border-radius:999px; color:#fff; border:0; cursor:pointer;
         font:600 12px Inter,-apple-system,system-ui,sans-serif;
         width:34px; height:34px; display:flex; align-items:center; justify-content:center;
         box-shadow:0 3px 10px rgba(13,27,42,.34); outline:2.5px solid #fff; }
  .pin:focus { outline:3px solid #0D1B2A; }
  .leaflet-control-attribution { font-size:9px; color:${ink}99; }
</style>
</head>
<body>
<div id="map"></div>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
  var map = L.map('map', { zoomControl: false, attributionControl: true, keyboard: true })
    .setView([${centre.lat}, ${centre.lng}], 13);

  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors'
  }).addTo(map);

  var markers = ${JSON.stringify(markers)};
  var bounds = [];
  var groups = {};

  markers.forEach(function (m) {
    var key = m.lat.toFixed(5) + ',' + m.lng.toFixed(5);
    (groups[key] = groups[key] || []).push(m);
    bounds.push([m.lat, m.lng]);
  });

  function send(payload) {
    window.ReactNativeWebView
      ? window.ReactNativeWebView.postMessage(payload)
      : window.parent.postMessage(payload, '*');
  }

  Object.keys(groups).forEach(function (key) {
    var group = groups[key];
    var first = group[0];
    var clustered = group.length > 1;
    var label = clustered
      ? group.length + ' places here, choose one'
      : first.title + ', score ' + first.score + ', open details';
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'pin';
    button.style.background = first.colour;
    button.setAttribute('aria-label', label);
    /* Visible pins used to be bare scores, which cannot identify a venue. */
    button.textContent = clustered ? String(group.length) : '';
    if (!clustered) {
      button.style.width = '18px';
      button.style.height = '18px';
    }

    var icon = L.divIcon({
      className: '',
      html: button.outerHTML,
      iconSize: [34, 34],
      iconAnchor: [17, 17]
    });

    L.marker([first.lat, first.lng], { icon: icon, title: label, alt: label, keyboard: true })
      .addTo(map)
      .on('click', function () {
        send(clustered ? 'cluster:' + group.map(function (m) { return m.id; }).join(',') : first.id);
      });
  });

  if (bounds.length > 1) map.fitBounds(bounds, { padding: [44, 44] });
</script>
</body>
</html>`;
}
