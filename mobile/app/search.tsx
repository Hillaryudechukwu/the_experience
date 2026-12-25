import React, { useEffect, useState } from 'react';
import { AccessibilityInfo, Pressable, TextInput, View } from 'react-native';

import { ApiError } from '../src/api/client';
import { useSearch } from '../src/api/hooks';
import { ExperienceCardView } from '../src/components/ExperienceCard';
import { Icon } from '../src/components/Icon';
import { TravelLimitNotice } from '../src/components/TravelLimitNotice';
import {
  Button,
  Chip,
  EmptyState,
  Gutter,
  LoadFailure,
  Loading,
  Note,
  Row,
  Screen,
  SectionHeader,
  T,
} from '../src/components/primitives';
import { useSession } from '../src/store/session';
import { radius, space, useTheme } from '../src/theme';
import { useBackTo } from '../src/lib/navigation';
import { travelLimitView, withoutTravelEcho, type TravelOverride } from '../src/lib/travelLimit';
import { useDebounced } from '../src/lib/useDebounced';

const EXAMPLES = [
  'Something romantic tonight',
  'A good place for my 6-year-old',
  'History within 20 minutes',
  'What can I do before my flight?',
  'Free things near me',
  'Good rainy-day picks',
];

function searchFailureMessage(error: unknown): string {
  if (error instanceof ApiError && error.status !== 0 && error.message.trim()) {
    return error.message;
  }

  return 'We could not reach search. Check your connection and try again.';
}

function has(value: unknown): boolean {
  return value !== undefined && value !== null && value !== false && value !== '' && !(Array.isArray(value) && value.length === 0);
}

const plain = (value: string) => value.trim().toLowerCase().replace(/\s+/g, ' ');

/**
 * What an empty result should say.
 *
 * "Try expanding the distance, the budget or the time" is only honest when the
 * search had a distance, a budget or a time in it. A sentence that read as
 * plain words had nothing to relax, and telling the traveller otherwise sent
 * them hunting for a setting that was never on.
 */
function emptyAdvice(
  interpreted: { understood_as: string[]; filters: Record<string, unknown> } | undefined,
  query: string,
): { freeText: boolean; relax: string[] } {
  const understood = (interpreted?.understood_as ?? []).filter((token) => plain(token) !== plain(query));
  const filters = interpreted?.filters ?? {};

  const relax = [
    has(filters.max_price_minor) || filters.free_only === true ? 'the budget' : null,
    has(filters.radius_metres) ? 'the distance' : null,
    has(filters.window_minutes) ? 'the time you have' : null,
  ].filter((entry): entry is string => entry !== null);

  return { freeText: !!interpreted && understood.length === 0 && relax.length === 0, relax };
}

function joinList(items: string[]): string {
  if (items.length <= 1) return items.join('');

  return `${items.slice(0, -1).join(', ')} or ${items[items.length - 1]}`;
}

/**
 * Natural-language search (Figma: 18).
 *
 * The interpretation is shown as chips *before* the results, so the traveller
 * can see how their sentence was read and correct it. That separation matters:
 * the chips are our inference, the cards below are place and availability data,
 * and blurring the two is how an app quietly loses trust.
 */
export default function Search() {
  const colors = useTheme();
  const goBack = useBackTo('/(tabs)');
  const [query, setQuery] = useState('');

  /*
   * Typing is the search. There is no separate submit step.
   *
   * The screen used to run only on onSubmitEditing, so a traveller typing a
   * place name watched an empty screen until they found the return key — and
   * on a soft keyboard, "search" is easy to miss. The return key still works
   * and now simply skips the wait.
   */
  const [immediate, setImmediate] = useState('');
  const debounced = useDebounced(query.trim());
  const submitted = immediate || debounced;

  /* A change to the travel limit belongs to the words it was made for. */
  const [adjusted, setAdjusted] = useState<{ query: string; travel: TravelOverride } | null>(null);
  const travel = adjusted?.query === submitted ? adjusted.travel : undefined;
  /* The search is sent from here, so a new location has to run it again. */
  useSession((state) => state.coords);

  const search = useSearch(submitted, submitted.length > 2, travel);
  const results = search.data?.data ?? [];
  const interpreted = search.data?.interpreted;
  const responseQuery = (interpreted?.query ?? submitted).trim();
  const city = useSession((state) => state.destinationName);
  const understood = interpreted?.understood_as ?? [];
  const limit = travelLimitView(search.data?.travel_constraint, understood, results.length);
  const structured = [
    ...withoutTravelEcho(understood).filter((token) => token.trim() !== ''),
    ...(limit.chip ? [limit.chip] : []),
  ];
  const travelMessage = (limit.notice ?? limit.empty)?.message;
  const searched = submitted.length > 2 && !search.isLoading && !search.isError && !!search.data;
  const advice = emptyAdvice(interpreted, submitted);

  /* A screen reader cannot see the list change, so say what came back. */
  useEffect(() => {
    if (!searched) return;

    AccessibilityInfo.announceForAccessibility(
      results.length === 0
        ? (travelMessage ?? `No matches for ${submitted}`)
        : [
            `${results.length} ${results.length === 1 ? 'experience fits' : 'experiences fit'} this`,
            ...(travelMessage ? [travelMessage] : []),
          ].join('. '),
    );
  }, [searched, results.length, submitted, travelMessage]);

  const changeTravel = (change: TravelOverride) =>
    setAdjusted({ query: submitted, travel: { ...travel, ...change } });

  /* Tapping an example, or clearing: both should take effect at once. */
  const run = (text: string) => {
    setQuery(text);
    setImmediate(text.trim());
  };

  return (
    <Screen>
      <Gutter style={{ paddingTop: space.sm }}>
        <Row gap={space.xs}>
          <Pressable
            accessibilityRole="button"
            onPress={goBack}
            hitSlop={12}
            accessibilityLabel="Back"
          >
            <Icon name="back" size={24} color={colors.text.primary} />
          </Pressable>
          <T variant="h2" style={{ flex: 1 }}>
            Search
          </T>
        </Row>

        <View
          style={{
            marginTop: space.md,
            flexDirection: 'row',
            alignItems: 'center',
            gap: space.xs,
            backgroundColor: colors.background.elevated,
            borderWidth: 1,
            borderColor: colors.border.subtle,
            borderRadius: radius.pill,
            paddingHorizontal: space.md,
          }}
        >
          <Icon name="search" size={18} color={colors.text.tertiary} />
          <TextInput
            accessibilityLabel="Search experiences"
            placeholder="What do you feel like doing?"
            placeholderTextColor={colors.text.tertiary}
            value={query}
            onChangeText={(text) => {
              setQuery(text);
              /* Let the debounce take over again once they resume typing. */
              setImmediate('');
            }}
            onSubmitEditing={() => setImmediate(query.trim())}
            returnKeyType="search"
            autoFocus
            style={{
              flex: 1,
              paddingVertical: 14,
              color: colors.text.primary,
              fontFamily: 'Inter_400Regular',
              fontSize: 16,
            }}
          />
          {query.length > 0 ? (
            <Pressable onPress={() => run('')} hitSlop={10} accessibilityRole="button" accessibilityLabel="Clear">
              <Icon name="close" size={18} color={colors.text.tertiary} />
            </Pressable>
          ) : null}
        </View>
      </Gutter>

      {submitted.length <= 2 ? (
        <Gutter>
          <SectionHeader title="Ask in your own words" caption="These all work" />
          <Row gap={space.xs} wrap>
            {EXAMPLES.map((example) => (
              <Chip key={example} label={example} onPress={() => run(example)} />
            ))}
          </Row>
        </Gutter>
      ) : null}

      {search.isLoading ? <Loading label="Reading your request" /> : null}

      {search.isError ? (
        <Gutter>
          <LoadFailure
            title="Search did not load"
            body={searchFailureMessage(search.error)}
            onRetry={() => search.refetch()}
          />
        </Gutter>
      ) : null}

      {interpreted && !search.isError ? (
        <Gutter style={{ marginTop: space.lg }}>
          <View
            style={{
              backgroundColor: colors.action.soft,
              borderRadius: radius.card,
              padding: space.md,
              gap: space.xs,
            }}
          >
            <Row gap={6}>
              <Icon name="sparkle" size={15} color={colors.action.onSoft} />
              <T variant="label" color={colors.action.onSoft}>
                Read as
              </T>
            </Row>

            {structured.length > 0 ? (
              <Row gap={6} wrap>
                {structured.map((token) => (
                  <View
                    key={token}
                    style={{
                      paddingVertical: 5,
                      paddingHorizontal: 10,
                      borderRadius: radius.pill,
                      backgroundColor: colors.background.elevated,
                    }}
                  >
                    <T variant="small" color={colors.text.primary}>
                      {token}
                    </T>
                  </View>
                ))}
              </Row>
            ) : (
              <T variant="small" color={colors.action.onSoft}>
                {city
                  ? `Searching ${city} for ‘${responseQuery}’`
                  : `Searching for ‘${responseQuery}’`}
              </T>
            )}

            <T variant="caption" color={colors.action.onSoft}>
              This is our interpretation. The results below come from place and availability data.
            </T>
          </View>
        </Gutter>
      ) : null}

      {limit.notice && !search.isError ? (
        <Gutter style={{ marginTop: space.sm }}>
          <TravelLimitNotice
            key={submitted}
            notice={limit.notice}
            minutes={search.data?.travel_constraint?.max_minutes ?? 0}
            onChange={changeTravel}
            onRetry={() => void search.refetch()}
          />
        </Gutter>
      ) : null}

      {/* The server's own sentence about the limit would only repeat the one above. */}
      {search.data?.notice && !travelMessage ? (
        <Gutter style={{ marginTop: space.sm }}>
          <Note tone="info">{search.data.notice}</Note>
        </Gutter>
      ) : null}

      {results.length > 0 && !search.isError ? (
        <Gutter>
          <SectionHeader
            title={`${results.length} experience${results.length === 1 ? '' : 's'} fit this`}
            caption="Ranked for you, closest fit first"
          />
          {results.map((card, index) => (
            <ExperienceCardView
              key={card.id}
              card={card}
              variant={index === 0 ? 'recommendation' : 'compact'}
              recommendationSetId={search.data?.recommendation_set_id}
              surface="search"
            />
          ))}
        </Gutter>
      ) : null}

      {searched && results.length === 0 ? (
        <Gutter>
          {limit.empty ? (
            <TravelLimitNotice
              key={submitted}
              notice={limit.empty}
              minutes={search.data?.travel_constraint?.max_minutes ?? 0}
              onChange={changeTravel}
              onRetry={() => void search.refetch()}
            />
          ) : advice.freeText ? (
            <EmptyState
              title={`No matches for ‘${submitted}’${city ? ` in ${city}` : ''}`}
              body="Check the spelling, try fewer or simpler words, or clear the search and start again."
              action={<Button label="Clear search" tone="secondary" onPress={() => run('')} />}
            />
          ) : (
            <EmptyState
              title="Nothing strong fits all your filters"
              body={
                advice.relax.length > 0
                  ? `Try relaxing ${joinList(advice.relax)}, or change what you typed.`
                  : 'Try fewer words, or take out one of the things we picked up above.'
              }
              action={<Button label="Clear search" tone="secondary" onPress={() => run('')} />}
            />
          )}
        </Gutter>
      ) : null}
    </Screen>
  );
}
