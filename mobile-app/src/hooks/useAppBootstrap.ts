import {
  Inter_400Regular,
  Inter_500Medium,
  Inter_600SemiBold,
  Inter_700Bold,
} from '@expo-google-fonts/inter';
import { useFonts } from 'expo-font';
import * as SplashScreen from 'expo-splash-screen';
import { useEffect } from 'react';

import { hydrateApiBaseUrl } from '@/src/api/baseUrl';
import { hydrateAppLanguage } from '@/src/i18n';
import { loadPersistedAuth } from '@/src/store/authStorage';
import { restoreAuth } from '@/src/store/authSlice';
import { useAppDispatch } from '@/src/store/hooks';

/**
 * Loads fonts, language, API base URL and the stored session, then hides the
 * splash screen. Returns true when the fonts are loaded.
 */
export function useAppBootstrap(): boolean {
  const dispatch = useAppDispatch();
  const [loaded, error] = useFonts({
    SpaceMono: require('../../assets/fonts/SpaceMono-Regular.ttf'),
    Inter_400Regular,
    Inter_500Medium,
    Inter_600SemiBold,
    Inter_700Bold,
  });

  useEffect(() => {
    let cancelled = false;
    (async () => {
      await hydrateAppLanguage();
      await hydrateApiBaseUrl();
      const auth = await loadPersistedAuth();
      if (!cancelled) {
        dispatch(restoreAuth(auth));
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [dispatch]);

  // Expo Router uses Error Boundaries to catch errors in the navigation tree.
  useEffect(() => {
    if (error) throw error;
  }, [error]);

  useEffect(() => {
    if (loaded) {
      SplashScreen.hideAsync();
    }
  }, [loaded]);

  return loaded;
}
