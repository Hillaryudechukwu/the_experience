import React, { useRef, useState } from 'react';
import { View } from 'react-native';

import { checkOrRequestLocationPermission, getDeviceCoords, isPermissionDeniedError } from '../lib/deviceLocation';
import { moreTime, type TravelAction, type TravelNotice, type TravelOverride } from '../lib/travelLimit';
import { useAnnounce } from '../lib/useAnnounce';
import { useSession } from '../store/session';
import { space } from '../theme';
import { Button, Note } from './primitives';

/** What happened to the travel limit, and what the traveller can do about it. */
export function TravelLimitNotice({
  notice,
  minutes,
  onChange,
  onRetry,
}: {
  notice: TravelNotice;
  minutes: number;
  onChange: (override: TravelOverride) => void;
  onRetry: () => void;
}) {
  const setCoords = useSession((state) => state.setCoords);
  const [locating, setLocating] = useState(false);
  const [locationProblem, setLocationProblem] = useState<string | null>(null);
  const busy = useRef(false);
  const longer = moreTime(minutes);

  /* Only ever from this button: a search never opens a permission prompt. */
  const useLocation = async () => {
    if (busy.current) return;
    busy.current = true;
    setLocating(true);
    setLocationProblem(null);
    try {
      const permission = await checkOrRequestLocationPermission(true);
      if (permission === 'denied') {
        setLocationProblem('Location access is off for this app. You can turn it on in settings, or remove the travel limit.');
        return;
      }
      if (permission !== 'granted') throw new Error('location_unavailable');
      const precision = useSession.getState().locationPrecision;
      /* Coarse unless they had already chosen precise. */
      await setCoords(await getDeviceCoords(), precision === 'precise' ? 'precise' : 'approximate');
      onRetry();
    } catch (cause) {
      setLocationProblem(
        isPermissionDeniedError(cause)
          ? 'Location access is off for this app. You can turn it on in settings, or remove the travel limit.'
          : 'We could not find your location. Try again, or remove the travel limit.',
      );
    } finally {
      busy.current = false;
      setLocating(false);
    }
  };

  useAnnounce(locationProblem ?? notice.message);

  const actions: Record<TravelAction, { label: string; run: () => void } | null> = {
    use_location: { label: 'Use my location', run: () => void useLocation() },
    remove: { label: 'Remove travel limit', run: () => onChange({ max_travel_minutes: 0 }) },
    more_time: longer === null ? null : { label: `Allow ${longer} minutes`, run: () => onChange({ max_travel_minutes: longer }) },
    walk: { label: 'Walking', run: () => onChange({ travel_mode: 'walk' }) },
    transit: { label: 'Public transport', run: () => onChange({ travel_mode: 'transit' }) },
    retry: { label: 'Try again', run: onRetry },
  };

  return (
    <View style={{ gap: space.xs }} accessibilityLiveRegion="polite">
      <Note tone={notice.tone}>{notice.message}</Note>
      {locationProblem ? <Note tone="warning">{locationProblem}</Note> : null}
      {notice.actions.length > 0 ? (
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: space.xs }}>
          {notice.actions.map((name) => {
            const action = actions[name];
            return action ? (
              <Button
                key={name}
                label={action.label}
                tone="secondary"
                loading={name === 'use_location' && locating}
                onPress={action.run}
              />
            ) : null;
          })}
        </View>
      ) : null}
    </View>
  );
}
